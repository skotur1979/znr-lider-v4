<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Observation;
use App\Models\WorkLocation;
use App\Services\WorkLocationActivityLinkService;
use App\Services\WorkLocationActivitySummaryService;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WorkLocationActivityIntegrityTest extends TestCase
{
    protected User $owner;

    protected User $foreignOwner;

    protected WorkLocation $location;

    protected WorkLocation $foreignLocation;

    protected WorkLocationActivityLinkService $links;

    protected function setUp(): void
    {
        parent::setUp();

        /*
        |--------------------------------------------------------------------------
        | Isolated test environment
        |--------------------------------------------------------------------------
        */

        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
        ) {
            throw new \RuntimeException(
                'Unsafe test database configuration.'
            );
        }

        $database = collect(
            DB::select('PRAGMA database_list')
        )->firstWhere('name', 'main');

        if (
            DB::connection()->getDriverName() !== 'sqlite'
            || ! $database
            || $database->file !== ''
        ) {
            throw new \RuntimeException(
                'Tests require an in-memory SQLite database.'
            );
        }

        DB::statement('PRAGMA foreign_keys = ON');

        Storage::fake('local');
        Storage::fake('public');

        Mail::fake();

        /*
         * Suppress observation notification events only.
         * The saving event and link validation remain active.
         */

        Event::fake([
            'eloquent.created: ' . Observation::class,
            'eloquent.updated: ' . Observation::class,
        ]);

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );

        $this->createSupportingTables();

        $this->runActivityMigrations();

        $this->owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->foreignOwner = $this->createUser(
            2,
            'org_admin'
        );

        $this->location = $this->createLocation(
            'Own location',
            1
        );

        $this->foreignLocation = $this->createLocation(
            'Foreign location',
            2
        );

        Auth::setUser($this->owner);

        $this->links = app(
            WorkLocationActivityLinkService::class
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Supporting tables
    |--------------------------------------------------------------------------
    */

    protected function createSupportingTables(): void
    {
        Schema::create('users', function (Blueprint $table): void {

            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('organization_name')->nullable();
            $table->string('role');
            $table->boolean('is_admin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->string('account_status')->default('active');
            $table->unsignedBigInteger('parent_user_id')->nullable();
            $table->boolean('can_manage_subusers')->default(false);
            $table->json('quick_actions')->nullable();
            $table->json('module_permissions')->nullable();
            $table->unsignedBigInteger('storage_quota_mb')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('employees', function (Blueprint $table): void {

            $table->id();
            $table->foreignId('user_id')
                ->constrained('users');
            $table->string('name');
            $table->timestamps();
            $table->softDeletes();
        });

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
            $table->text('url')->nullable();
            $table->string('ip_address')->nullable();
            $table->timestamps();
        });

        Schema::create('observations', function (Blueprint $table): void {

            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('source')->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();

            $table->date('incident_date');
            $table->string('observation_type');
            $table->string('priority')->nullable();
            $table->string('location');
            $table->text('item');
            $table->string('potential_incident_type')->nullable();
            $table->string('picture_path')->nullable();
            $table->text('action')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedBigInteger('responsible_user_id')->nullable();
            $table->json('notification_emails')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status')->default('Not started');
            $table->text('comments')->nullable();
            $table->string('reporter_contact')->nullable();
            $table->string('voice_note')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->date('due_soon_notified_for')->nullable();
            $table->date('overdue_notified_for')->nullable();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Actual migrations
    |--------------------------------------------------------------------------
    */

    protected function runActivityMigrations(): void
    {
        $migrations = [

            '2026_12_08_170000_create_work_locations_table.php',

            '2026_12_10_190000_add_work_location_id_to_observations_table.php',
        ];

        foreach ($migrations as $filename) {

            $migration = require database_path(
                'migrations/' . $filename
            );

            $migration->up();
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Test data
    |--------------------------------------------------------------------------
    */

    protected function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null
    ): User {

        DB::table('users')->insert([

            'id' => $id,
            'name' => 'Test user ' . $id,
            'email' => 'test' . $id . '@example.test',

            'organization_name' =>
                'Test organization ' . ($parentId ?? $id),

            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => false,
            'is_active' => true,
            'account_status' => 'active',

            'quick_actions' => json_encode([
                'work_locations',
                'observations',
            ]),

            'module_permissions' =>
                $permissions === null
                    ? null
                    : json_encode($permissions),

            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    protected function createLocation(
        string $name,
        int $ownerId
    ): WorkLocation {

        $id = DB::table('work_locations')->insertGetId([

            'user_id' => $ownerId,
            'name' => $name,
            'type' => WorkLocation::TYPE_SITE,
            'status' => WorkLocation::STATUS_ACTIVE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return WorkLocation::query()->findOrFail($id);
    }

    protected function observationData(
        array $overrides = []
    ): array {

        return array_replace([

            'user_id' => 1,
            'source' => 'internal',
            'incident_date' => today()->toDateString(),
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Warehouse',
            'item' => 'Test observation',
            'potential_incident_type' => 'Test hazard',
            'status' => 'Not started',
            'notification_emails' => [],
            'work_location_id' => null,

        ], $overrides);
    }

    protected function assertLinkRejected(
        callable $callback
    ): void {

        try {

            $callback();

            $this->fail(
                'Invalid work location link was accepted.'
            );

        } catch (ValidationException $exception) {

            $this->assertArrayHasKey(
                'data.work_location_id',
                $exception->errors()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Observations
    |--------------------------------------------------------------------------
    */

    public function test_observation_can_be_saved_without_location(): void
    {
        $record = Observation::query()->create(
            $this->observationData()
        );

        $this->assertNotNull($record->id);

        $this->assertNull(
            $record->fresh()->work_location_id
        );

        $this->assertDatabaseCount(
            'observations',
            1
        );
    }

    public function test_observation_is_saved_once_with_own_location(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        $this->assertDatabaseCount(
            'observations',
            1
        );

        $this->assertDatabaseHas('observations', [
            'id' => $record->id,
            'user_id' => 1,
            'work_location_id' => $this->location->id,
            'location' => 'Warehouse',
            'status' => 'Not started',
        ]);

        $this->assertSame(
            $this->location->id,
            $record->fresh()->workLocation->id
        );
    }

    public function test_foreign_location_is_rejected_when_creating_observation(): void
    {
        $this->assertLinkRejected(function (): void {

            Observation::query()->create(
                $this->observationData([
                    'work_location_id' =>
                        $this->foreignLocation->id,
                ])
            );
        });

        $this->assertDatabaseCount(
            'observations',
            0
        );
    }

    public function test_foreign_location_is_rejected_when_updating_observation(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        $this->assertLinkRejected(
            function () use ($record): void {

                $record->update([
                    'work_location_id' =>
                        $this->foreignLocation->id,
                ]);
            }
        );

        $this->assertSame(
            $this->location->id,
            $record->fresh()->work_location_id
        );

        $this->assertDatabaseCount(
            'observations',
            1
        );
    }

    public function test_nonexistent_location_is_rejected(): void
    {
        $this->assertLinkRejected(function (): void {

            Observation::query()->create(
                $this->observationData([
                    'work_location_id' => 999999,
                ])
            );
        });

        $this->assertDatabaseCount(
            'observations',
            0
        );
    }

    public function test_inactive_location_cannot_receive_new_observation(): void
    {
        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => WorkLocation::STATUS_INACTIVE,
            ]);

        $this->assertLinkRejected(function (): void {

            Observation::query()->create(
                $this->observationData([
                    'work_location_id' => $this->location->id,
                ])
            );
        });

        $this->assertDatabaseCount(
            'observations',
            0
        );
    }

    public function test_existing_observation_remains_editable_after_location_deactivation(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => WorkLocation::STATUS_INACTIVE,
            ]);

        $this->assertTrue(
            $record->update([
                'status' => 'In progress',
            ])
        );

        $this->assertDatabaseHas('observations', [
            'id' => $record->id,
            'work_location_id' => $this->location->id,
            'status' => 'In progress',
        ]);
    }

    public function test_soft_deleted_location_preserves_observation_and_history(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        /*
         * Simulate the final database state of a soft-deleted
         * location without invoking the assignment lifecycle.
         */

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $record->refresh();

        $this->assertFalse($record->trashed());

        $this->assertSame(
            $this->location->id,
            $record->work_location_id
        );

        $this->assertTrue(
            $record->workLocation->trashed()
        );

        $this->assertTrue(
            $record->update([
                'status' => 'In progress',
            ])
        );

        $this->assertLinkRejected(function (): void {

            Observation::query()->create(
                $this->observationData([
                    'work_location_id' => $this->location->id,
                ])
            );
        });

        $this->assertDatabaseCount(
            'observations',
            1
        );
    }

    public function test_existing_link_can_be_removed_without_deleting_observation(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        $this->assertTrue(
            $record->update([
                'work_location_id' => null,
            ])
        );

        $this->assertNull(
            $record->fresh()->work_location_id
        );

        $this->assertDatabaseCount(
            'observations',
            1
        );
    }

    public function test_location_selector_is_scoped_to_organization(): void
    {
        $options = $this->links->options();

        $this->assertArrayHasKey(
            $this->location->id,
            $options
        );

        $this->assertArrayNotHasKey(
            $this->foreignLocation->id,
            $options
        );
    }

    public function test_user_without_location_permission_cannot_create_link(): void
    {
        $subuser = $this->createUser(
            3,
            'org_user',
            1,
            [
                'observations' => [
                    'view',
                    'create',
                    'update',
                ],

                'work_locations' => [],
            ]
        );

        Auth::setUser($subuser);

        $this->assertFalse(
            WorkLocationResource::canViewAny()
        );

        $this->assertSame(
            [],
            $this->links->options()
        );

        $this->assertLinkRejected(function (): void {

            Observation::query()->create(
                $this->observationData([
                    'work_location_id' => $this->location->id,
                ])
            );
        });

        $record = Observation::query()->create(
            $this->observationData()
        );

        $this->assertNull(
            $record->fresh()->work_location_id
        );

        $this->assertDatabaseCount(
            'observations',
            1
        );
    }

    public function test_user_without_location_permission_can_update_existing_observation(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        $subuser = $this->createUser(
            3,
            'org_user',
            1,
            [
                'observations' => [
                    'view',
                    'update',
                ],

                'work_locations' => [],
            ]
        );

        Auth::setUser($subuser);

        $this->assertFalse(
            $this->links->canShowSelector($record)
        );

        $this->assertTrue(
            $record->update([
                'status' => 'In progress',
            ])
        );

        $this->assertSame(
            $this->location->id,
            $record->fresh()->work_location_id
        );

        $this->assertLinkRejected(
            function () use ($record): void {

                $record->update([
                    'work_location_id' => null,
                ]);
            }
        );

        $this->assertSame(
            $this->location->id,
            $record->fresh()->work_location_id
        );
    }

    public function test_positive_observation_preserves_existing_workflow(): void
    {
        $record = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
                'observation_type' => 'Positive Observation',
                'target_date' => today()->addDays(10)->toDateString(),
                'responsible' => 'Test responsible person',
            ])
        );

        $record->refresh();

        $this->assertSame(
            $this->location->id,
            $record->work_location_id
        );

        $this->assertSame(
            'Complete',
            $record->status
        );

        $this->assertNull($record->priority);
        $this->assertNull($record->responsible);
        $this->assertNull($record->target_date);
        $this->assertNotNull($record->completed_at);
    }

    public function test_summary_counts_only_linked_active_observations(): void
    {
        Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
                'status' => 'Not started',
            ])
        );

        Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
                'status' => 'In progress',
            ])
        );

        Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
                'observation_type' => 'Positive Observation',
            ])
        );

        Observation::query()->create(
            $this->observationData()
        );

        $deleted = Observation::query()->create(
            $this->observationData([
                'work_location_id' => $this->location->id,
            ])
        );

        DB::table('observations')
            ->where('id', $deleted->id)
            ->update([
                'deleted_at' => now(),
            ]);

        Auth::setUser($this->foreignOwner);

        Observation::query()->create(
            $this->observationData([
                'user_id' => 2,
                'work_location_id' => $this->foreignLocation->id,
            ])
        );

        Auth::setUser($this->owner);

        $service = app(
            WorkLocationActivitySummaryService::class
        );

        $summary = $service->observations(
            $this->location
        );

        $this->assertNotNull($summary);

        $this->assertSame(
            3,
            $summary['total']
        );

        $this->assertSame(
            1,
            $summary['not_started']
        );

        $this->assertSame(
            1,
            $summary['in_progress']
        );

        $this->assertSame(
            1,
            $summary['completed']
        );

        $this->assertNotEmpty(
            $summary['view_url']
        );

        $this->assertNotEmpty(
            $summary['create_url']
        );

        $this->assertNull(
            $service->observations(
                $this->foreignLocation
            )
        );
    }

    public function test_summary_is_hidden_without_observation_permission(): void
    {
        $subuser = $this->createUser(
            3,
            'org_user',
            1,
            [
                'work_locations' => [
                    'view',
                ],

                'observations' => [],
            ]
        );

        Auth::setUser($subuser);

        $this->assertTrue(
            WorkLocationResource::canView(
                $this->location
            )
        );

        $service = app(
            WorkLocationActivitySummaryService::class
        );

        $this->assertFalse(
            $service->canViewObservations(
                $this->location
            )
        );

        $this->assertNull(
            $service->observations(
                $this->location
            )
        );
    }
}