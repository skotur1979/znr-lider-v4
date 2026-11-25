<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureLegalAccepted;
use App\Http\Middleware\EnsureSuperAdminEmail2FA;
use App\Http\Middleware\SessionTimeout;
use App\Models\QrCode;
use App\Models\User;
use App\Services\QrCodeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * HTTP security tests for the existing Observations QR administration routes.
 *
 * The test database MUST be a private, in-memory SQLite database. Only
 * unrelated legal-acceptance, 2FA and session-timeout middleware are bypassed;
 * route authentication and EnsureApplicationAccess remain active.
 */
class ObservationsQrAdminSecurityTest extends TestCase
{
    private User $ownerA;

    private User $ownerB;

    private User $memberA;

    private User $memberB;

    private User $superAdmin;

    private QrCode $qrA;

    private QrCode $qrB;

    protected function setUp(): void
    {
        parent::setUp();

        // Fail before ANY database write if the test environment is unsafe.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Observations QR admin tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        // These are unrelated to the QR authorization contract being tested.
        // Authentication and EnsureApplicationAccess are deliberately NOT disabled.
        $this->withoutMiddleware([
            EnsureLegalAccepted::class,
            EnsureSuperAdminEmail2FA::class,
            SessionTimeout::class,
        ]);

        $this->createMinimalSchema();

        $this->ownerA = $this->newUser('org_admin', 'owner-a');
        $this->ownerB = $this->newUser('org_admin', 'owner-b');
        $this->memberA = $this->newUser('org_user', 'member-a', $this->ownerA, ['view']);
        $this->memberB = $this->newUser('org_user', 'member-b', $this->ownerB, ['update']);
        $this->superAdmin = $this->newUser('super_admin', 'superadmin');

        $service = app(QrCodeService::class);
        $this->qrA = $service->getOrCreateForObservationOwner($this->ownerA, $this->ownerA);
        $this->qrB = $service->getOrCreateForObservationOwner($this->ownerB, $this->ownerB);
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('qr_codes');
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

        Schema::create('qr_codes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->string('type', 50);
            $table->string('qrable_type')->nullable();
            $table->unsignedBigInteger('qrable_id')->nullable();
            $table->string('token', 64)->unique();
            $table->string('name')->nullable();
            $table->json('metadata')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('scan_count')->default(0);
            $table->timestamp('last_scanned_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'qrable_type', 'qrable_id'], 'qr_codes_subject_unique');
        });
    }

    private function newUser(
        string $role,
        string $tag,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $id = DB::table('users')->insertGetId([
            'name' => 'QR Admin Test '.$tag,
            'email' => $tag.'@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'parent_user_id' => $parent?->id,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['observations']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode(['observations' => $permissions]),
        ]);

        return User::query()->findOrFail($id);
    }

    private function adminUrl(string $name): string
    {
        return route($name);
    }

    public function test_guest_cannot_open_qr_admin_or_regenerate_token(): void
    {
        $oldToken = $this->qrA->token;

        $this->get($this->adminUrl('observation.qr.admin'))->assertRedirect();
        $this->post($this->adminUrl('observation.qr.regenerate'))->assertRedirect();

        $this->assertSame($oldToken, $this->qrA->fresh()->token);
        $this->assertDatabaseCount('qr_codes', 2);
    }

    public function test_organization_admin_can_view_only_its_existing_qr(): void
    {
        $this->actingAs($this->ownerA);

        $this->get($this->adminUrl('observation.qr.admin'))->assertOk();

        $this->assertDatabaseCount('qr_codes', 2);
        $this->assertDatabaseHas('qr_codes', [
            'id' => $this->qrA->id,
            'owner_id' => $this->ownerA->id,
            'qrable_id' => $this->ownerA->id,
            'type' => 'observation_report',
        ]);
        $this->assertSame($this->qrB->token, $this->qrB->fresh()->token);
    }

    public function test_other_organization_admin_keeps_its_separate_qr(): void
    {
        $tokenA = $this->qrA->token;

        $this->actingAs($this->ownerB);
        $this->get($this->adminUrl('observation.qr.admin'))->assertOk();
        $this->post($this->adminUrl('observation.qr.regenerate'))
            ->assertRedirect($this->adminUrl('observation.qr.admin'));

        $this->assertSame($tokenA, $this->qrA->fresh()->token);
        $this->assertNotSame($this->qrB->token, $this->qrB->fresh()->token);
        $this->assertDatabaseCount('qr_codes', 2);
    }

    public function test_view_only_subuser_cannot_open_poster_or_pdf(): void
    {
        $this->actingAs($this->memberA);

        $this->get($this->adminUrl('observation.qr.admin'))->assertForbidden();
        $this->get($this->adminUrl('observation.qr.download.pdf'))->assertForbidden();
    }

    public function test_create_only_subuser_can_view_poster_but_not_change_qr(): void
    {
        DB::table('users')->where('id', $this->memberA->id)->update([
            'module_permissions' => json_encode(['observations' => ['create']]),
        ]);
        $this->actingAs($this->memberA->fresh());

        $oldToken = $this->qrA->token;
        $this->get($this->adminUrl('observation.qr.admin'))->assertOk();
        $this->post($this->adminUrl('observation.qr.regenerate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.deactivate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.activate'))->assertForbidden();

        $this->assertSame($oldToken, $this->qrA->fresh()->token);
        $this->assertTrue($this->qrA->fresh()->is_active);
    }

    public function test_update_only_subuser_can_manage_but_not_view_poster(): void
    {
        DB::table('users')->where('id', $this->memberA->id)->update([
            'module_permissions' => json_encode(['observations' => ['update']]),
        ]);
        $this->actingAs($this->memberA->fresh());

        $oldToken = $this->qrA->token;
        $this->get($this->adminUrl('observation.qr.admin'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.regenerate'))
            ->assertRedirect($this->adminUrl('observation.qr.admin'));
        $this->assertNotSame($oldToken, $this->qrA->fresh()->token);

        $this->post($this->adminUrl('observation.qr.deactivate'))
            ->assertRedirect($this->adminUrl('observation.qr.admin'));
        $this->assertFalse($this->qrA->fresh()->is_active);

        $this->post($this->adminUrl('observation.qr.activate'))
            ->assertRedirect($this->adminUrl('observation.qr.admin'));
        $this->assertTrue($this->qrA->fresh()->is_active);
        $this->assertSame($this->qrB->token, $this->qrB->fresh()->token);
    }

    public function test_view_only_subuser_cannot_mutate_qr(): void
    {
        $this->actingAs($this->memberA);

        $oldToken = $this->qrA->token;
        $this->post($this->adminUrl('observation.qr.regenerate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.deactivate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.activate'))->assertForbidden();

        $this->assertSame($oldToken, $this->qrA->fresh()->token);
        $this->assertTrue($this->qrA->fresh()->is_active);
    }

    public function test_superadmin_cannot_manage_organization_qr(): void
    {
        $this->actingAs($this->superAdmin);

        $this->get($this->adminUrl('observation.qr.admin'))->assertForbidden();
        $this->get($this->adminUrl('observation.qr.download.pdf'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.regenerate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.deactivate'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.activate'))->assertForbidden();

        $this->assertSame($this->qrA->token, $this->qrA->fresh()->token);
        $this->assertSame($this->qrB->token, $this->qrB->fresh()->token);
    }

    public function test_posted_owner_parameters_cannot_change_another_organization_qr(): void
    {
        $this->actingAs($this->memberB);

        $originalA = $this->qrA->token;
        $originalB = $this->qrB->token;

        $this->post($this->adminUrl('observation.qr.regenerate'), [
            'owner_id' => $this->ownerA->id,
            'qrable_id' => $this->ownerA->id,
            'user_id' => $this->ownerA->id,
        ])->assertRedirect($this->adminUrl('observation.qr.admin'));

        $this->assertSame($originalA, $this->qrA->fresh()->token);
        $this->assertNotSame($originalB, $this->qrB->fresh()->token);
    }

    public function test_disabled_organization_module_denies_admin_qr_actions(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update([
            'quick_actions' => json_encode([]),
        ]);
        $this->actingAs($this->ownerA->fresh());

        $this->get($this->adminUrl('observation.qr.admin'))->assertForbidden();
        $this->post($this->adminUrl('observation.qr.regenerate'))->assertForbidden();
        $this->assertSame($this->qrA->token, $this->qrA->fresh()->token);
    }

    public function test_inactive_organization_admin_is_blocked_by_access_middleware(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update(['is_active' => false]);
        $this->actingAs($this->ownerA->fresh());

        $this->get($this->adminUrl('observation.qr.admin'))
            ->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_inactive_parent_blocks_subuser_access(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update(['is_active' => false]);
        $this->actingAs($this->memberA);

        $this->post($this->adminUrl('observation.qr.regenerate'))
            ->assertRedirect(route('filament.admin.auth.login'));
        $this->assertSame($this->qrA->token, $this->qrA->fresh()->token);
    }
}
