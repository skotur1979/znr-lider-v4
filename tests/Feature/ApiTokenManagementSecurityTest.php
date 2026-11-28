<?php

namespace Tests\Feature;

use App\Filament\Pages\ApiAccess;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class ApiTokenManagementSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $member;
    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Testovi smiju koristiti isključivo
         * SQLite bazu u memoriji.
         */
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'API token tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('users');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('parent_user_id')->nullable();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role');
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('quick_actions')->nullable();
            $table->json('module_permissions')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create(
            'personal_access_tokens',
            function (Blueprint $table): void {
                $table->id();
                $table->morphs('tokenable');
                $table->string('name');
                $table->string('token', 64)->unique();
                $table->text('abilities')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable()->index();
                $table->timestamps();
            }
        );

        $this->ownerA = $this->newUser(1, 'org_admin');
        $this->ownerB = $this->newUser(2, 'org_admin');
        $this->member = $this->newUser(
            3,
            'org_user',
            $this->ownerA->id
        );
        $this->superAdmin = $this->newUser(
            4,
            'super_admin'
        );

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );
    }

    private function newUser(
        int $id,
        string $role,
        ?int $parentId = null
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'parent_user_id' => $parentId,
            'name' => "API token user {$id}",
            'email' => "api-token-{$id}@example.test",
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode([]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function generate(
        string $name = 'Power BI',
        int $days = 90
    ): string {
        $component = Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->set('tokenName', $name)
            ->set('expiresInDays', $days)
            ->call('createToken')
            ->assertHasNoErrors();

        $plaintext = $component->instance()->issuedToken;

        $this->assertIsString($plaintext);
        $this->assertNotEmpty($plaintext);

        return $plaintext;
    }

    public function test_only_organization_administrator_can_access_page(): void
    {
        $this->actingAs($this->ownerA);
        $this->assertTrue(ApiAccess::canAccess());

        $this->actingAs($this->member);
        $this->assertFalse(ApiAccess::canAccess());

        $this->actingAs($this->superAdmin);
        $this->assertFalse(ApiAccess::canAccess());

        auth()->logout();
        $this->assertFalse(ApiAccess::canAccess());
    }

    public function test_subuser_and_superadmin_cannot_mount_page(): void
    {
        Livewire::actingAs($this->member)
            ->test(ApiAccess::class)
            ->assertForbidden();

        Livewire::actingAs($this->superAdmin)
            ->test(ApiAccess::class)
            ->assertForbidden();
    }

    public function test_inactive_organization_admin_cannot_access_page(): void
    {
        DB::table('users')
            ->where('id', $this->ownerA->id)
            ->update(['is_active' => false]);

        Livewire::actingAs($this->ownerA->fresh())
            ->test(ApiAccess::class)
            ->assertForbidden();
    }

    public function test_token_is_read_only_scoped_and_expires(): void
    {
        $plaintext = $this->generate('Power BI', 30);

        $token = $this->ownerA->tokens()->sole();

        $this->assertSame(
            'ZNR API v1 - Power BI',
            $token->name
        );

        $this->assertSame(
            ['api:read'],
            $token->abilities
        );

        $this->assertFalse($token->can('api:write'));

        $this->assertNotSame(
            $plaintext,
            $token->token
        );

        $this->assertSame(
            hash(
                'sha256',
                explode('|', $plaintext, 2)[1]
            ),
            $token->token
        );

        $this->assertNotNull($token->expires_at);

        $this->assertTrue(
            $token->expires_at->between(
                now()->addDays(29),
                now()->addDays(31)
            )
        );
    }

    public function test_created_token_does_not_belong_to_another_organization(): void
    {
        $this->generate();

        $this->assertSame(
            1,
            $this->ownerA->tokens()->count()
        );

        $this->assertSame(
            0,
            $this->ownerB->tokens()->count()
        );
    }

    public function test_issued_plaintext_is_cleared_on_dismissal(): void
    {
        $page = Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->set('tokenName', 'External system')
            ->call('createToken');

        $this->assertNotNull(
            $page->instance()->issuedToken
        );

        $page->call('clearIssuedToken');

        $this->assertNull(
            $page->instance()->issuedToken
        );

        $this->assertSame(
            1,
            $this->ownerA->tokens()->count()
        );
    }

    public function test_invalid_name_and_expiration_are_rejected(): void
    {
        Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->set('tokenName', 'x')
            ->set('expiresInDays', 366)
            ->call('createToken')
            ->assertHasErrors([
                'tokenName',
                'expiresInDays',
            ]);

        $this->assertSame(
            0,
            $this->ownerA->tokens()->count()
        );
    }

    public function test_at_most_five_active_tokens_can_be_created(): void
    {
        $this->actingAs($this->ownerA);

        for ($i = 1; $i <= 5; $i++) {
            $this->ownerA->createToken(
                "ZNR API v1 - integration-{$i}",
                ['api:read'],
                now()->addDays(90)
            );
        }

        Livewire::test(ApiAccess::class)
            ->set('tokenName', 'One too many')
            ->call('createToken');

        $this->assertSame(
            5,
            $this->ownerA->tokens()->count()
        );
    }

    public function test_revoke_token_is_scoped_to_logged_in_owner(): void
    {
        $owned = $this->ownerA->createToken(
            'ZNR API v1 - Owned',
            ['api:read'],
            now()->addDays(90)
        );

        $foreign = $this->ownerB->createToken(
            'ZNR API v1 - Foreign',
            ['api:read'],
            now()->addDays(90)
        );

        Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->call(
                'revokeToken',
                $owned->accessToken->id
            );

        $this->assertSame(
            0,
            $this->ownerA->tokens()->count()
        );

        $this->assertSame(
            1,
            $this->ownerB->tokens()->count()
        );

        $this->assertNotNull(
            $foreign->accessToken->fresh()
        );
    }

    public function test_foreign_token_cannot_be_revoked_with_forged_id(): void
    {
        $foreign = $this->ownerB->createToken(
            'ZNR API v1 - Foreign',
            ['api:read'],
            now()->addDays(90)
        );

        Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->call(
                'revokeToken',
                $foreign->accessToken->id
            )
            ->assertNotFound();

        $this->assertSame(
            1,
            $this->ownerB->tokens()->count()
        );
    }

    public function test_non_api_token_cannot_be_revoked_from_this_page(): void
    {
        $other = $this->ownerA->createToken(
            'Different service',
            ['other:read'],
            now()->addDays(90)
        );

        Livewire::actingAs($this->ownerA)
            ->test(ApiAccess::class)
            ->call(
                'revokeToken',
                $other->accessToken->id
            )
            ->assertNotFound();

        $this->assertSame(
            1,
            $this->ownerA->tokens()->count()
        );
    }

    public function test_expired_tokens_are_not_listed_as_active(): void
    {
        $this->ownerA->createToken(
            'ZNR API v1 - Old',
            ['api:read'],
            now()->subDay()
        );

        $this->ownerA->createToken(
            'ZNR API v1 - Active',
            ['api:read'],
            now()->addDays(30)
        );

        $this->ownerB->createToken(
            'ZNR API v1 - Foreign',
            ['api:read'],
            now()->addDays(30)
        );

        $this->actingAs($this->ownerA);

        $page = Livewire::test(ApiAccess::class);

        $tokens = $page->instance()->activeTokens();

        $this->assertCount(1, $tokens);

        $this->assertSame(
            'ZNR API v1 - Active',
            $tokens->first()->name
        );

        $this->assertArrayNotHasKey(
            'token',
            $tokens->first()->getAttributes()
        );
    }
}
