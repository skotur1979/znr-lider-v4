<?php

namespace Tests\Feature;

use App\Filament\Resources\Observations\ObservationResource;
use App\Models\Observation;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Tenant ownership and Filament Resource authorization contract tests.
 *
 * These tests exercise the same Resource query and record-binding scope used by
 * Filament. They are NOT a substitute for separate HTTP/Livewire action tests.
 * Data is created only in an explicitly verified SQLite :memory: database.
 */
class ObservationsFilamentSecurityTest extends TestCase
{
    private User $ownerA;
    private User $ownerB;
    private User $memberA;
    private User $superAdmin;
    private Observation $observationA;
    private Observation $observationB;
    private int $userSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $safe = app()->environment('testing')
            && config('database.default') === 'sqlite'
            && config('database.connections.sqlite.database') === ':memory:'
            && blank(config('database.connections.sqlite.url'));

        if (! $safe) {
            throw new RuntimeException(
                'Observations Filament tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        $this->createMinimalSchema();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');
        $this->memberA = $this->newUser('org_user', $this->ownerA, ['view']);
        $this->superAdmin = $this->newUser('super_admin');

        $this->observationA = $this->newObservation($this->ownerA, 'A - Own observation');
        $this->observationB = $this->newObservation($this->ownerB, 'B - Foreign observation');
    }

    private function createMinimalSchema(): void
    {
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
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('source', 50)->default('internal');
            $table->date('incident_date');
            $table->string('observation_type')->default('Negative Observation');
            $table->string('priority')->nullable();
            $table->string('location');
            $table->text('item');
            $table->string('status')->default('Not started');
            $table->string('picture_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function newUser(
        string $role,
        ?User $parent = null,
        ?array $permissions = null
    ): User {
        $n = ++$this->userSequence;
        $id = DB::table('users')->insertGetId([
            'parent_user_id' => $parent?->id,
            'name' => 'Observations Test User '.$n,
            'email' => 'obs-filament-'.$n.'@example.test',
            'password' => 'unused-in-tests',
            'role' => $role,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'quick_actions' => json_encode(['observations']),
            'module_permissions' => $permissions === null
                ? null
                : json_encode(['observations' => $permissions]),
        ]);

        return User::query()->findOrFail($id);
    }

    private function newObservation(User $owner, string $item): Observation
    {
        $id = DB::table('observations')->insertGetId([
            'user_id' => $owner->id,
            'incident_date' => '2026-11-25',
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Production',
            'item' => $item,
            'status' => 'Not started',
        ]);

        return Observation::query()->findOrFail($id);
    }

    private function changePermissions(User $user, array $permissions): User
    {
        DB::table('users')->where('id', $user->id)->update([
            'module_permissions' => json_encode(['observations' => $permissions]),
        ]);

        return $user->fresh();
    }

    public function test_organization_admin_query_is_tenant_scoped(): void
    {
        $this->actingAs($this->ownerA);

        $ids = ObservationResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->observationA->id], $ids);
    }

    public function test_subuser_uses_parent_organization_query_scope(): void
    {
        $this->actingAs($this->memberA);

        $ids = ObservationResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing([$this->observationA->id], $ids);
    }

    public function test_foreign_record_is_not_resolvable_by_filament_record_binding_query(): void
    {
        $this->actingAs($this->memberA);

        $this->assertFalse(
            ObservationResource::getRecordRouteBindingEloquentQuery()
                ->whereKey($this->observationB->id)
                ->exists()
        );
    }

    public function test_own_record_is_resolvable_by_filament_record_binding_query(): void
    {
        $this->actingAs($this->memberA);

        $this->assertTrue(
            ObservationResource::getRecordRouteBindingEloquentQuery()
                ->whereKey($this->observationA->id)
                ->exists()
        );
    }

    public function test_superadmin_query_sees_both_organizations(): void
    {
        $this->actingAs($this->superAdmin);

        $ids = ObservationResource::getEloquentQuery()->pluck('id')->all();
        $this->assertEqualsCanonicalizing(
            [$this->observationA->id, $this->observationB->id],
            $ids
        );
    }

    public function test_view_only_subuser_cannot_create_edit_or_delete(): void
    {
        $this->actingAs($this->memberA);

        $this->assertTrue(ObservationResource::canViewAny());
        $this->assertTrue(ObservationResource::canView($this->observationA));
        $this->assertFalse(ObservationResource::canCreate());
        $this->assertFalse(ObservationResource::canEdit($this->observationA));
        $this->assertFalse(ObservationResource::canDelete($this->observationA));
    }

    public function test_update_only_subuser_can_edit_but_not_delete_or_create(): void
    {
        $member = $this->changePermissions($this->memberA, ['update']);
        $this->actingAs($member);

        $this->assertFalse(ObservationResource::canViewAny());
        $this->assertFalse(ObservationResource::canCreate());
        $this->assertTrue(ObservationResource::canEdit($this->observationA));
        $this->assertFalse(ObservationResource::canDelete($this->observationA));
    }

    public function test_delete_only_subuser_cannot_edit_but_can_delete(): void
    {
        $member = $this->changePermissions($this->memberA, ['delete']);
        $this->actingAs($member);

        $this->assertFalse(ObservationResource::canCreate());
        $this->assertFalse(ObservationResource::canEdit($this->observationA));
        $this->assertTrue(ObservationResource::canDelete($this->observationA));
        $this->assertTrue(ObservationResource::canRestore($this->observationA));
        $this->assertTrue(ObservationResource::canForceDelete($this->observationA));
    }

    public function test_other_tenant_record_is_not_editable_or_deletable(): void
    {
        $member = $this->changePermissions($this->memberA, ['view', 'update', 'delete']);
        $this->actingAs($member);

        $this->assertFalse(ObservationResource::canView($this->observationB));
        $this->assertFalse(ObservationResource::canEdit($this->observationB));
        $this->assertFalse(ObservationResource::canDelete($this->observationB));
        $this->assertFalse(ObservationResource::canRestore($this->observationB));
        $this->assertFalse(ObservationResource::canForceDelete($this->observationB));
    }

    public function test_disabled_module_blocks_navigation_and_create(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update([
            'quick_actions' => json_encode([]),
        ]);
        $this->actingAs($this->memberA->fresh());

        $this->assertFalse(ObservationResource::canViewAny());
        $this->assertFalse(ObservationResource::canCreate());
        $this->assertFalse(ObservationResource::canEdit($this->observationA));
    }

    public function test_superadmin_can_view_and_edit_but_cannot_create(): void
    {
        $this->actingAs($this->superAdmin);

        $this->assertTrue(ObservationResource::canView($this->observationA));
        $this->assertTrue(ObservationResource::canEdit($this->observationB));
        $this->assertFalse(ObservationResource::canCreate());
    }

    public function test_create_ownership_ignores_forged_user_id(): void
    {
        $member = $this->changePermissions($this->memberA, ['create']);
        $this->actingAs($member);

        $data = ObservationResource::fillOwnershipData([
            'user_id' => $this->ownerB->id,
            'item' => 'Attempted forged tenant',
        ]);

        $this->assertSame($this->ownerA->id, $data['user_id']);
    }

    public function test_soft_deleted_records_remain_tenant_scoped_in_resource_query(): void
    {
        DB::table('observations')->where('id', $this->observationA->id)->update([
            'deleted_at' => now(),
        ]);
        $this->actingAs($this->memberA);

        $ids = ObservationResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($this->observationA->id, $ids);
        $this->assertNotContains($this->observationB->id, $ids);
    }
}
