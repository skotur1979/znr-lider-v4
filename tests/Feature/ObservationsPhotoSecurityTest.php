<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureLegalAccepted;
use App\Http\Middleware\EnsureSuperAdminEmail2FA;
use App\Http\Middleware\SessionTimeout;
use App\Models\Observation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

/**
 * Isolated security tests for the authorized Observations photo endpoint.
 * Never writes to production data: testing environment + SQLite :memory: only.
 */
class ObservationsPhotoSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private Observation $photoA;
    private Observation $photoB;

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Photo tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        // Only unrelated legal consent / 2FA / idle timeout are bypassed.
        // Authentication, EnsureApplicationAccess and tenant checks stay active.
        $this->withoutMiddleware([
            EnsureLegalAccepted::class,
            EnsureSuperAdminEmail2FA::class,
            SessionTimeout::class,
        ]);

        Storage::fake('local');
        Storage::fake('public');

        Schema::dropIfExists('observations');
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

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->date('incident_date')->nullable();
            $table->string('observation_type')->nullable();
            $table->string('location')->nullable();
            $table->text('item')->nullable();
            $table->string('picture_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        $this->ownerA = $this->newUser(1, 'org_admin');
        $this->ownerB = $this->newUser(2, 'org_admin');
        $this->memberA = $this->newUser(3, 'org_user', $this->ownerA->id, ['view']);
        $this->photoA = $this->newObservation($this->ownerA->id, 'observations/a.png');
        $this->photoB = $this->newObservation($this->ownerB->id, 'observations/b.png');

        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL/nwAAAABJRU5ErkJggg==',
            true
        );

        Storage::disk('local')->put('observations/a.png', $png);
        Storage::disk('local')->put('observations/b.png', $png);
    }

    private function newUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'name' => 'Photo Test '.$id,
            'email' => 'photo-test-'.$id.'@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['observations']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode(['observations' => $permissions]),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newObservation(int $ownerId, string $path): Observation
    {
        $id = DB::table('observations')->insertGetId([
            'user_id' => $ownerId,
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'location' => 'Production',
            'item' => 'Test photo',
            'picture_path' => $path,
        ]);

        return Observation::query()->findOrFail($id);
    }

    private function url(Observation $photo): string
    {
        return route('observations.photos.show', ['observation' => $photo->id]);
    }

    public function test_guest_must_sign_in_to_open_photo(): void
    {
        $this->get($this->url($this->photoA))->assertRedirect();
    }

    public function test_owner_can_open_private_photo(): void
    {
        $this->actingAs($this->ownerA);

        $this->get($this->url($this->photoA))
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Cache-Control');
    }

    public function test_same_tenant_subuser_with_view_permission_can_open_photo(): void
    {
        $this->actingAs($this->memberA);

        $this->get($this->url($this->photoA))->assertOk();
    }

    public function test_subuser_without_view_permission_is_denied(): void
    {
        DB::table('users')->where('id', $this->memberA->id)->update([
            'module_permissions' => json_encode(['observations' => ['update']]),
        ]);
        $this->actingAs($this->memberA->fresh());

        $this->get($this->url($this->photoA))->assertForbidden();
    }

    public function test_owner_cannot_open_other_organizations_photo(): void
    {
        $this->actingAs($this->ownerA);

        $this->get($this->url($this->photoB))->assertNotFound();
    }

    public function test_disabled_module_denies_photo_access(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update([
            'quick_actions' => json_encode([]),
        ]);
        $this->actingAs($this->ownerA->fresh());

        $this->get($this->url($this->photoA))->assertForbidden();
    }

    public function test_soft_deleted_observation_photo_is_not_served(): void
    {
        DB::table('observations')->where('id', $this->photoA->id)->update([
            'deleted_at' => now(),
        ]);
        $this->actingAs($this->ownerA);

        $this->get($this->url($this->photoA))->assertNotFound();
    }

    public function test_unsafe_stored_path_is_never_served(): void
    {
        DB::table('observations')->where('id', $this->photoA->id)->update([
            'picture_path' => 'observations/../b.png',
        ]);
        $this->actingAs($this->ownerA);

        $this->get($this->url($this->photoA))->assertNotFound();
    }

    public function test_legacy_public_photo_is_available_through_authorized_route(): void
    {
        Storage::disk('local')->delete('observations/a.png');
        Storage::disk('public')->put(
            'observations/a.png',
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScL/nwAAAABJRU5ErkJggg=='
            )
        );
        $this->actingAs($this->ownerA);

        $this->get($this->url($this->photoA))->assertOk();
    }
}
