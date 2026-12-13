<?php

namespace Tests\Feature;

use App\Filament\Resources\Observations\Pages\CreateObservation;
use App\Filament\Resources\Observations\Pages\EditObservation;
use App\Filament\Resources\Observations\Pages\ListObservations;
use App\Models\Observation;
use App\Models\User;
use Filament\Actions\DeleteAction;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use App\Services\StorageQuotaService;
use Illuminate\Http\UploadedFile;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Real Filament/Livewire create, edit, delete and tenant-security tests.
 *
 * These tests are allowed to write ONLY to an explicitly verified SQLite
 * :memory: database. They never run migrations against MySQL and use fake
 * mail and public storage. Restore / force-delete scenarios use real
 * Filament table actions, including authorization and tenant isolation.
 */
class ObservationsLivewireCrudSecurityTest extends TestCase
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

        // Safety guard: MUST execute before Schema, storage, mail or test data.
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new RuntimeException(
                'Observations Livewire CRUD tests require testing + SQLite :memory:. No database was modified.'
            );
        }

        Mail::fake();
        Storage::fake('public');
        Storage::fake('local');

        $this->createMinimalSchema();

        /*
         * Prepare work locations and the optional observation
         * link using the actual application migrations.
         */
        (require database_path(
            'migrations/2026_12_08_170000_create_work_locations_table.php'
        ))->up();

        (require database_path(
            'migrations/2026_12_10_190000_add_work_location_id_to_observations_table.php'
        ))->up();

        $this->ownerA = $this->newUser('org_admin');
        $this->ownerB = $this->newUser('org_admin');
        $this->memberA = $this->newUser('org_user', $this->ownerA, ['view']);
        $this->superAdmin = $this->newUser('super_admin');

        // Fixtures bypass model events; only operations under test use them.
        $this->observationA = $this->newObservation($this->ownerA, 'Original A observation');
        $this->observationB = $this->newObservation($this->ownerB, 'Original B observation');

        Filament::setCurrentPanel('admin');
    }

    private function createMinimalSchema(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('observations');
        Schema::dropIfExists('work_locations');
        Schema::dropIfExists('employees');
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
            $table->unsignedBigInteger('storage_quota_mb')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // Used by the "responsible" suggestions on the Filament form.
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('name');
            $table->json('pdf')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('observations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('source', 50)->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();
            $table->date('incident_date');
            $table->string('observation_type', 191)->default('Negative Observation');
            $table->string('priority')->nullable();
            $table->string('location', 255);
            $table->text('item');
            $table->string('potential_incident_type')->nullable();
            $table->text('action')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedBigInteger('responsible_user_id')->nullable();
            $table->date('due_soon_notified_for')->nullable();
            $table->date('overdue_notified_for')->nullable();
            $table->json('notification_emails')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status')->default('Not started');
            $table->timestamp('completed_at')->nullable();
            $table->text('comments')->nullable();
            $table->string('reporter_contact')->nullable();
            $table->text('voice_note')->nullable();
            $table->string('picture_path')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        // LogsActivity hooks execute on real create/edit/delete operations.
        Schema::create('activity_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->string('module')->nullable();
            $table->string('action')->nullable();
            $table->string('record_type')->nullable();
            $table->unsignedBigInteger('record_id')->nullable();
            $table->string('title')->nullable();
            $table->text('description')->nullable();
            $table->string('url')->nullable();
            $table->string('ip_address')->nullable();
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
            'name' => 'Livewire Test User '.$n,
            'email' => 'livewire-observation-'.$n.'@example.test',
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
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Production',
            'potential_incident_type' => 'Other',
            'item' => $item,
            'status' => 'Not started',
        ]);

        return Observation::query()->findOrFail($id);
    }

    private function permissions(User $user, array $permissions): User
    {
        DB::table('users')->where('id', $user->id)->update([
            'module_permissions' => json_encode([
                'observations' => $permissions,
            ]),
        ]);

        return $user->fresh();
    }

    private function validForm(array $overrides = []): array
    {
        return array_replace([
            'incident_date' => now()->toDateString(),
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Production',
            'potential_incident_type' => 'Other',
            'item' => 'New Livewire observation',
            'action' => 'Corrective action to be determined',
            'status' => 'Not started',
            'notification_emails' => [],
        ], $overrides);
    }

    public function test_org_admin_creates_record_for_own_tenant_despite_forged_owner(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'user_id' => $this->ownerB->id,
                'item' => 'Created with forged user id',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerA->id,
            'item' => 'Created with forged user id',
        ]);
        $this->assertDatabaseMissing('observations', [
            'user_id' => $this->ownerB->id,
            'item' => 'Created with forged user id',
        ]);
    }

    public function test_subuser_with_view_and_create_permissions_can_create_for_parent_tenant(): void
    {
        $this->actingAs($this->permissions($this->memberA, ['view', 'create']));

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm(['item' => 'Member created observation']))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerA->id,
            'item' => 'Member created observation',
        ]);
    }

    public function test_view_only_subuser_cannot_open_create_page(): void
    {
        $this->actingAs($this->memberA);

        Livewire::test(CreateObservation::class)
            ->assertRedirect();

        $this->assertDatabaseCount('observations', 2);
    }

    public function test_disabled_module_blocks_create_page(): void
    {
        DB::table('users')->where('id', $this->ownerA->id)->update([
            'quick_actions' => json_encode([]),
        ]);

        $this->actingAs($this->permissions($this->memberA, ['view', 'create']));

        Livewire::test(CreateObservation::class)
            ->assertForbidden();

        $this->assertDatabaseCount('observations', 2);
    }

    public function test_required_item_is_validated_before_create(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm(['item' => '']))
            ->call('create')
            ->assertHasFormErrors(['item' => 'required']);

        $this->assertDatabaseCount('observations', 2);
    }

    public function test_edit_saves_data_but_cannot_change_owner(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->fillForm([
                'item' => 'Edited by Livewire',
                'user_id' => $this->ownerB->id,
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('observations', [
            'id' => $this->observationA->id,
            'user_id' => $this->ownerA->id,
            'item' => 'Edited by Livewire',
        ]);
    }

    public function test_subuser_with_view_and_update_can_save_own_tenant_record(): void
    {
        $this->actingAs($this->permissions($this->memberA, ['view', 'update']));

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->fillForm(['item' => 'Updated by subuser'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            'Updated by subuser',
            $this->observationA->fresh()->item
        );
    }

    public function test_view_only_subuser_cannot_open_edit_page(): void
    {
        $this->actingAs($this->memberA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])->assertForbidden();

        $this->assertSame(
            'Original A observation',
            $this->observationA->fresh()->item
        );
    }

    public function test_foreign_tenant_record_cannot_be_opened_for_edit(): void
    {
        $this->actingAs($this->permissions($this->memberA, ['view', 'update']));

        Livewire::test(EditObservation::class, [
            'record' => $this->observationB->id,
        ])->assertNotFound();

        $this->assertSame(
            'Original B observation',
            $this->observationB->fresh()->item
        );
    }

    public function test_superadmin_cannot_create_business_observation(): void
    {
        $this->actingAs($this->superAdmin);

        Livewire::test(CreateObservation::class)
            ->assertForbidden();

        $this->assertDatabaseCount('observations', 2);
    }

    public function test_positive_observation_has_no_corrective_workflow(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Correct PPE usage noticed',
                'observation_type' => 'Positive Observation',
                'priority' => null,
                'potential_incident_type' => null,
                'status' => 'Complete',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $saved = Observation::query()
            ->where('item', 'Correct PPE usage noticed')
            ->firstOrFail();

        $this->assertSame('Complete', $saved->status);
        $this->assertNull($saved->priority);
        $this->assertNull($saved->responsible_user_id);
        $this->assertNull($saved->target_date);
        $this->assertNotNull($saved->completed_at);
    }

    public function test_user_without_delete_permission_cannot_delete_via_edit_action(): void
    {
        $this->actingAs($this->permissions($this->memberA, ['view', 'update']));

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])->callAction(DeleteAction::class);

        $this->assertNull($this->observationA->fresh()->deleted_at);
    }

    public function test_org_admin_can_soft_delete_via_edit_action(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])->callAction(DeleteAction::class);

        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($this->observationA->id)->deleted_at
        );
        $this->assertDatabaseHas('observations', [
            'id' => $this->observationA->id,
            'user_id' => $this->ownerA->id,
        ]);
    }

    // -------------------------------------------------------------------------
    // Livewire table actions: restore, force delete and tenant isolation.
    // No production data is accessed; SQLite :memory: safety guard is in setUp().
    // -------------------------------------------------------------------------

    private function markTrashed(Observation $observation): Observation
    {
        // Fixture state only; action under test remains a real Filament action.
        DB::table('observations')->where('id', $observation->id)->update([
            'deleted_at' => now(),
        ]);

        return Observation::withTrashed()->findOrFail($observation->id);
    }

    private function prepareSqliteForObservationTable(): void
    {
        // ObservationResource::getYearOptions() uses MySQL YEAR().
        // Register the equivalent function ONLY for SQLite in-memory tests.
        DB::connection()->getPdo()->sqliteCreateFunction(
            'YEAR',
            static fn ($date): ?int => $date === null
                ? null
                : (int) substr((string) $date, 0, 4),
            1
        );
    }

    public function test_trashed_filter_stays_within_current_organization(): void
    {
        $trashedA = $this->markTrashed($this->observationA);
        $trashedB = $this->markTrashed($this->observationB);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        Livewire::test(ListObservations::class)
            ->assertCanNotSeeTableRecords([$trashedA, $trashedB])
            ->filterTable('record_state', 'trashed')
            ->assertCanSeeTableRecords([$trashedA])
            ->assertCanNotSeeTableRecords([$trashedB]);
    }

    public function test_organization_admin_can_restore_its_trashed_observation(): void
    {
        $trashed = $this->markTrashed($this->observationA);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->callAction(TestAction::make(RestoreAction::class)->table($trashed));

        $this->assertNull(
            Observation::withTrashed()->findOrFail($trashed->id)->deleted_at
        );
        $this->assertDatabaseHas('observations', [
            'id' => $trashed->id,
            'user_id' => $this->ownerA->id,
        ]);
    }

    public function test_subuser_without_delete_permission_cannot_restore(): void
    {
        $trashed = $this->markTrashed($this->observationA);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->permissions($this->memberA, ['view', 'update']));

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->assertActionHidden(TestAction::make(RestoreAction::class)->table($trashed));

        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($trashed->id)->deleted_at
        );
    }

    public function test_org_admin_cannot_restore_another_tenants_record(): void
    {
        $trashedB = $this->markTrashed($this->observationB);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        $component = Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->assertCanNotSeeTableRecords([$trashedB]);

        try {
            $component->callAction(TestAction::make(RestoreAction::class)->table($trashedB));
            $this->fail('Foreign tenant record unexpectedly resolved for restore.');
        } catch (ActionNotResolvableException $exception) {
            $this->assertStringContainsString(
                'no longer exists',
                $exception->getMessage()
            );
        }

        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($trashedB->id)->deleted_at
        );
    }

    public function test_organization_admin_can_permanently_delete_own_trashed_record(): void
    {
        $trashed = $this->markTrashed($this->observationA);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->callAction(TestAction::make(ForceDeleteAction::class)->table($trashed));

        $this->assertDatabaseMissing('observations', ['id' => $trashed->id]);
        $this->assertDatabaseHas('observations', ['id' => $this->observationB->id]);
    }

    public function test_subuser_without_delete_permission_cannot_force_delete(): void
    {
        $trashed = $this->markTrashed($this->observationA);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->permissions($this->memberA, ['view', 'update']));

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->assertActionHidden(TestAction::make(ForceDeleteAction::class)->table($trashed));

        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($trashed->id)->deleted_at
        );
    }

    public function test_other_tenant_record_cannot_be_force_deleted(): void
    {
        $trashedB = $this->markTrashed($this->observationB);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        $component = Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->assertCanNotSeeTableRecords([$trashedB]);

        try {
            $component->callAction(TestAction::make(ForceDeleteAction::class)->table($trashedB));
            $this->fail('Foreign tenant record unexpectedly resolved for force delete.');
        } catch (ActionNotResolvableException $exception) {
            $this->assertStringContainsString(
                'no longer exists',
                $exception->getMessage()
            );
        }

        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($trashedB->id)->deleted_at
        );
    }

    public function test_subuser_with_view_and_delete_can_restore_own_tenant_record(): void
    {
        $trashed = $this->markTrashed($this->observationA);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->permissions($this->memberA, ['view', 'delete']));

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->callAction(TestAction::make(RestoreAction::class)->table($trashed));

        $this->assertNull(
            Observation::withTrashed()->findOrFail($trashed->id)->deleted_at
        );
    }

    public function test_superadmin_can_restore_other_organizations_record(): void
    {
        $trashedB = $this->markTrashed($this->observationB);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->superAdmin);

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->callAction(TestAction::make(RestoreAction::class)->table($trashedB));

        $this->assertNull(
            Observation::withTrashed()->findOrFail($trashedB->id)->deleted_at
        );
    }

    public function test_bulk_force_delete_does_not_affect_foreign_tenant(): void
    {
        $trashedA = $this->markTrashed($this->observationA);
        $trashedB = $this->markTrashed($this->observationB);
        $this->prepareSqliteForObservationTable();
        $this->actingAs($this->ownerA);

        Livewire::test(ListObservations::class)
            ->filterTable('record_state', 'trashed')
            ->selectTableRecords([$trashedA->id, $trashedB->id])
            ->callAction(TestAction::make(ForceDeleteBulkAction::class)->table()->bulk());

        $this->assertDatabaseMissing('observations', ['id' => $trashedA->id]);
        $this->assertNotNull(
            Observation::withTrashed()->findOrFail($trashedB->id)->deleted_at
        );
    }

    // -------------------------------------------------------------------------
    // Form-level storage quota: the gallery and camera must be checked equally.
    // -------------------------------------------------------------------------

    private function exhaustOwnerAStorageQuota(): void
    {
        // Existing picture in the owner's observations consumes exactly 1 MiB.
        DB::table('users')->where('id', $this->ownerA->id)->update([
            'storage_quota_mb' => 1,
        ]);

        $path = 'observations/already-stored-photo.png';
        Storage::disk('public')->put($path, str_repeat('x', 1024 * 1024));
        DB::table('observations')->where('id', $this->observationA->id)->update([
            'picture_path' => $path,
        ]);

        $this->assertSame(
            1.0,
            app(StorageQuotaService::class)->usedMbForOwner($this->ownerA->id)
        );
    }

    public function test_camera_photo_is_rejected_when_organization_quota_is_full(): void
    {
        $this->exhaustOwnerAStorageQuota();
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Camera over quota should not be saved',
                'camera_picture' => UploadedFile::fake()->image('camera.png')->size(250),
            ]))
            ->call('create')
            ->assertHasFormErrors(['camera_picture']);

        $this->assertDatabaseMissing('observations', [
            'item' => 'Camera over quota should not be saved',
        ]);
    }

    public function test_gallery_photo_is_rejected_when_organization_quota_is_full(): void
    {
        $this->exhaustOwnerAStorageQuota();
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Gallery over quota should not be saved',
                'picture_path' => UploadedFile::fake()->image('gallery.png')->size(250),
            ]))
            ->call('create')
            ->assertHasFormErrors(['picture_path']);

        $this->assertDatabaseMissing('observations', [
            'item' => 'Gallery over quota should not be saved',
        ]);
    }
    public function test_create_ignores_picture_path_from_url(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::withQueryParams([
            'picture_path' => 'observations/foreign.jpg',
        ])
            ->test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'URL photo injection test',
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertDatabaseHas('observations', [
            'user_id' => $this->ownerA->id,
            'item' => 'URL photo injection test',
            'picture_path' => null,
        ]);
    }

    public function test_create_rejects_foreign_photo_path(): void
    {
        $foreignPath = 'observations/foreign-tenant.jpg';

        Storage::disk('public')->put(
            $foreignPath,
            'foreign-photo-content'
        );

        DB::table('observations')
            ->where('id', $this->observationB->id)
            ->update(['picture_path' => $foreignPath]);

        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Forged photo create test',
                'picture_path' => [$foreignPath],
            ]))
            ->call('create')
            ->assertHasFormErrors(['picture_path']);

        $this->assertDatabaseMissing('observations', [
            'item' => 'Forged photo create test',
        ]);

        Storage::disk('public')->assertExists($foreignPath);
    }

    public function test_edit_rejects_foreign_photo_but_keeps_original(): void
    {
        $ownPath = 'observations/own-photo.jpg';
        $foreignPath = 'observations/foreign-photo.jpg';

        $photo = UploadedFile::fake()->image('fixture.jpg');
        $content = file_get_contents($photo->getRealPath());

        Storage::disk('public')->put($ownPath, $content);
        Storage::disk('public')->put($foreignPath, $content);

        DB::table('observations')
            ->where('id', $this->observationA->id)
            ->update(['picture_path' => $ownPath]);

        DB::table('observations')
            ->where('id', $this->observationB->id)
            ->update(['picture_path' => $foreignPath]);

        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->fillForm(['picture_path' => [$foreignPath]])
            ->call('save')
            ->assertHasFormErrors(['picture_path']);

        $this->assertSame(
            $ownPath,
            $this->observationA->fresh()->picture_path
        );

        Storage::disk('public')->assertExists($foreignPath);

        // Normalno uređivanje mora zadržati postojeću sliku.
        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->fillForm(['item' => 'Updated without replacing photo'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(
            $ownPath,
            $this->observationA->fresh()->picture_path
        );

        Storage::disk('public')->assertExists($ownPath);
    }
    public function test_replacing_shared_photo_preserves_other_record(): void
    {
        $path = 'observations/shared-photo.png';

        $fixture = UploadedFile::fake()->image('original.png');

        $image = file_get_contents(
            $fixture->getRealPath()
        );

        Storage::disk('public')->put($path, $image);
        Storage::disk('local')->put($path, $image);

        DB::table('observations')
            ->whereIn('id', [
                $this->observationA->id,
                $this->observationB->id,
            ])
            ->update(['picture_path' => $path]);

        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->set('data.picture_path', [])
            ->set(
                'data.picture_path',
                UploadedFile::fake()->image('replacement.png')
            )
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNotSame(
            $path,
            $this->observationA->fresh()->picture_path
        );
            Storage::disk('local')->assertExists(
                $this->observationA->fresh()->picture_path
            );

            Storage::disk('public')->assertMissing(
                $this->observationA->fresh()->picture_path
            );

        $this->assertSame(
            $path,
            $this->observationB->fresh()->picture_path
        );

        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_edit_never_deletes_photo_from_other_directory(): void
    {
        $path = 'inspection-findings/source.png';

        $fixture = UploadedFile::fake()->image('source.png');

        $image = file_get_contents(
            $fixture->getRealPath()
        );

        Storage::disk('public')->put($path, $image);

        DB::table('observations')
            ->where('id', $this->observationA->id)
            ->update(['picture_path' => $path]);

        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->set('data.picture_path', [])
            ->set(
                'data.picture_path',
                UploadedFile::fake()->image('replacement.png')
            )
            ->call('save')
            ->assertHasNoFormErrors();
            $this->assertNotSame(
                $path,
                $this->observationA->fresh()->picture_path
            );

            Storage::disk('local')->assertExists(
                $this->observationA->fresh()->picture_path
            );

            Storage::disk('public')->assertMissing(
                $this->observationA->fresh()->picture_path
            );

        Storage::disk('public')->assertExists($path);
    }

    public function test_replacing_migrated_photo_preserves_both_copies(): void
    {
        $path = 'observations/migrated-photo.png';

        $fixture = UploadedFile::fake()->image('original.png');

        $image = file_get_contents(
            $fixture->getRealPath()
        );

        Storage::disk('public')->put($path, $image);
        Storage::disk('local')->put($path, $image);

        DB::table('observations')
            ->where('id', $this->observationA->id)
            ->update(['picture_path' => $path]);

        $this->actingAs($this->ownerA);

        Livewire::test(EditObservation::class, [
            'record' => $this->observationA->id,
        ])
            ->set('data.picture_path', [])
            ->set(
                'data.picture_path',
                UploadedFile::fake()->image('replacement.png')
            )
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertNotSame(
            $path,
            $this->observationA->fresh()->picture_path
        );
        Storage::disk('local')->assertExists(
            $this->observationA->fresh()->picture_path
        );

        Storage::disk('public')->assertMissing(
            $this->observationA->fresh()->picture_path
        );

        Storage::disk('public')->assertExists($path);
        Storage::disk('local')->assertExists($path);
    }


    public function test_camera_photo_is_stored_privately(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Private camera upload test',
                'camera_picture' =>
                    UploadedFile::fake()->image('camera-private.png'),
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $record = \App\Models\Observation::query()
            ->where('item', 'Private camera upload test')
            ->firstOrFail();

        $this->assertStringStartsWith(
            'observations/',
            $record->picture_path
        );

        Storage::disk('local')
            ->assertExists($record->picture_path);

        Storage::disk('public')
            ->assertMissing($record->picture_path);
    }

    public function test_gallery_photo_is_stored_privately(): void
    {
        $this->actingAs($this->ownerA);

        Livewire::test(CreateObservation::class)
            ->fillForm($this->validForm([
                'item' => 'Private gallery upload test',
                'picture_path' =>
                    UploadedFile::fake()->image('gallery-private.png'),
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $record = \App\Models\Observation::query()
            ->where('item', 'Private gallery upload test')
            ->firstOrFail();

        $this->assertStringStartsWith(
            'observations/',
            $record->picture_path
        );

        Storage::disk('local')
            ->assertExists($record->picture_path);

        Storage::disk('public')
            ->assertMissing($record->picture_path);
    }

}
