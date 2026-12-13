<?php

namespace Tests\Feature;

use App\Exports\IncidentsExport;
use App\Filament\Resources\Incidents\IncidentResource;
use App\Filament\Resources\Incidents\Pages\CreateIncident;
use App\Filament\Resources\Incidents\Pages\ListIncidents;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\Incident;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\WorkLocationActivitySummaryService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class IncidentLocationIntegrityTest extends TestCase
{
    protected User $owner;

    protected User $foreignOwner;

    protected WorkLocation $location;

    protected WorkLocation $foreignLocation;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Strict test environment isolation.
         */

        if (
            ! app()->environment('testing')
            || app()->configurationIsCached()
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

        /*
         * SQLite compatibility for the existing
         * YEAR(date_occurred) resource query.
         */

        DB::connection()
            ->getPdo()
            ->sqliteCreateFunction(
                'YEAR',
                static function ($value): ?int {
                    if ($value === null || $value === '') {
                        return null;
                    }

                    return (int) substr(
                        (string) $value,
                        0,
                        4
                    );
                },
                1
            );

        Storage::fake('local');
        Storage::fake('public');

        Mail::fake();

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );

        $this->travelTo(
            now()
                ->setDate(2026, 12, 12)
                ->setTime(12, 0)
        );

        $this->createSupportingTables();

        $this->runLocationMigrations();

        $this->owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->foreignOwner = $this->createUser(
            2,
            'org_admin'
        );

        $this->location = $this->createLocation(
            'Own work location',
            1
        );

        $this->foreignLocation = $this->createLocation(
            'Foreign work location',
            2
        );

        $this->actingAs($this->owner);
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | Isolated test schema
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

            /*
             * Used by the existing storage quota service.
             */

            $table->text('pdf')->nullable();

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

        /*
         * Existing production-compatible incident schema,
         * before introducing work_location_id.
         */

        Schema::create('incidents', function (Blueprint $table): void {

            $table->id();

            $table->string('location', 191);

            $table->enum(
                'type_of_incident',
                ['LTA', 'MTA', 'FAA']
            );

            $table->enum(
                'permanent_or_temporary',
                ['Permanent', 'Temporary']
            );

            $table->date('date_occurred')->nullable();
            $table->date('date_of_return')->nullable();
            $table->integer('working_days_lost')->nullable();
            $table->text('causes_of_injury')->nullable();
            $table->text('accident_injury_type')->nullable();
            $table->string('injured_body_part', 191)->nullable();
            $table->string('image_path', 191)->nullable();
            $table->string('investigation_report', 191)->nullable();
            $table->string('other', 191)->nullable();

            $table->timestamps();

            $table->boolean('active')->default(true);

            $table->softDeletes();

            $table->foreignId('user_id')
                ->constrained('users')
                ->cascadeOnDelete();
        });
    }

    protected function runLocationMigrations(): void
    {
        (require database_path(
            'migrations/2026_12_08_170000_create_work_locations_table.php'
        ))->up();

        (require database_path(
            'migrations/2026_12_12_193000_add_work_location_id_to_incidents_table.php'
        ))->up();

        $this->assertSame(
            1,
            (int) DB::selectOne(
                'PRAGMA foreign_keys'
            )->foreign_keys
        );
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
            'name' => 'Incident test user ' . $id,
            'email' => 'incident' . $id . '@example.test',

            'organization_name' =>
                'Test organization ' . ($parentId ?? $id),

            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => false,
            'is_active' => true,
            'account_status' => 'active',

            'quick_actions' => json_encode([
                'incidents',
                'work_locations',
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

    protected function incidentData(
        array $overrides = []
    ): array {

        return array_replace([

            'user_id' => $this->owner->id,

            'location' => 'Test production area',

            'type_of_incident' => 'LTA',

            'permanent_or_temporary' => 'Permanent',

            'date_occurred' => '2026-12-07',

            'date_of_return' => '2026-12-11',

            'working_days_lost' => 3,

            'causes_of_injury' => 'Test cause',

            'accident_injury_type' => 'Test injury',

            'injured_body_part' => 'Test body part',

            'investigation_report' => [],

            'work_location_id' => null,

        ], $overrides);
    }

    protected function newIncident(
        array $overrides = []
    ): Incident {

        return Incident::query()->create(
            $this->incidentData($overrides)
        );
    }

    protected function assertLocationRejected(
        callable $callback
    ): void {

        try {

            $callback();

            $this->fail(
                'Invalid incident location link was accepted.'
            );

        } catch (ValidationException $exception) {

            $this->assertArrayHasKey(
                'data.work_location_id',
                $exception->errors()
            );
        }
    }

    protected function summary(): ?array
    {
        return app(
            WorkLocationActivitySummaryService::class
        )->incidents(
            $this->location->fresh()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Location integrity
    |--------------------------------------------------------------------------
    */

    public function test_incidents_can_be_saved_with_or_without_location(): void
    {
        $unlinked = $this->newIncident();

        $linked = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $this->assertNull(
            $unlinked->fresh()->work_location_id
        );

        $this->assertSame(
            $this->location->id,
            $linked->fresh()->work_location_id
        );

        $this->assertSame(
            $this->location->id,
            $linked->fresh()->workLocation->id
        );

        $this->assertSame(
            'Test production area',
            $linked->fresh()->location
        );

        $this->assertSame(
            3,
            (int) $linked->fresh()->working_days_lost
        );

        $this->assertDatabaseCount(
            'incidents',
            2
        );
    }

    public function test_foreign_location_is_rejected_on_create_and_update(): void
    {
        $this->assertLocationRejected(
            fn () => $this->newIncident([
                'work_location_id' =>
                    $this->foreignLocation->id,
            ])
        );

        $this->assertDatabaseCount(
            'incidents',
            0
        );

        $incident = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $this->assertLocationRejected(
            fn () => $incident->update([
                'work_location_id' =>
                    $this->foreignLocation->id,
            ])
        );

        $this->assertSame(
            $this->location->id,
            $incident->fresh()->work_location_id
        );

        $this->assertSame(
            0,
            DB::connection()->transactionLevel()
        );
    }

    public function test_invalid_location_identifiers_are_rejected(): void
    {
        foreach ([-1, 0, 999999, 'invalid'] as $locationId) {

            $this->assertLocationRejected(
                fn () => $this->newIncident([
                    'work_location_id' => $locationId,
                ])
            );
        }

        $this->assertDatabaseCount(
            'incidents',
            0
        );
    }

    public function test_inactive_and_archived_locations_reject_new_incidents(): void
    {
        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        $this->assertLocationRejected(
            fn () => $this->newIncident([
                'work_location_id' => $this->location->id,
            ])
        );

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'active',
                'archived_at' => now(),
            ]);

        $this->assertLocationRejected(
            fn () => $this->newIncident([
                'work_location_id' => $this->location->id,
            ])
        );

        $this->assertDatabaseCount(
            'incidents',
            0
        );
    }

    public function test_existing_incident_history_survives_location_deactivation_and_deletion(): void
    {
        $incident = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        $this->assertTrue(
            $incident->update([
                'date_of_return' => '2026-12-14',
                'working_days_lost' => 4,
            ])
        );

        $this->assertSame(
            $this->location->id,
            $incident->fresh()->work_location_id
        );

        $this->assertSame(
            4,
            (int) $incident->fresh()->working_days_lost
        );

        $inactiveSummary = $this->summary();

        $this->assertSame(
            1,
            $inactiveSummary['total']
        );

        $this->assertNull(
            $inactiveSummary['create_url']
        );

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $incident->refresh();

        $this->assertSame(
            $this->location->id,
            $incident->work_location_id
        );

        $this->assertTrue(
            $incident->workLocation->trashed()
        );

        $this->assertTrue(
            $incident->update([
                'other' => 'Existing incident updated',
            ])
        );

        $this->assertSame(
            'Existing incident updated',
            $incident->fresh()->other
        );
    }

    public function test_location_permission_does_not_block_existing_incident_workflow(): void
    {
        $incident = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'incidents' => [
                    'view',
                    'create',
                    'update',
                ],

                'work_locations' => [],
            ]
        );

        $this->actingAs($member);

        $this->assertFalse(
            WorkLocationResource::canViewAny()
        );

        $this->assertTrue(
            IncidentResource::canEdit($incident)
        );

        $this->assertTrue(
            $incident->update([
                'other' => 'Authorized incident update',
            ])
        );

        $this->assertSame(
            $this->location->id,
            $incident->fresh()->work_location_id
        );

        $this->assertLocationRejected(
            fn () => $incident->fresh()->update([
                'work_location_id' => null,
            ])
        );

        $this->assertLocationRejected(
            fn () => $this->newIncident([
                'work_location_id' => $this->location->id,
            ])
        );

        $this->assertNull(
            $this->newIncident()
                ->fresh()
                ->work_location_id
        );

        $this->assertNull(
            $this->summary()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Existing incident business rules
    |--------------------------------------------------------------------------
    */

    public function test_mta_and_faa_clear_return_date_and_lost_days(): void
    {
        foreach (['MTA', 'FAA'] as $type) {

            $incident = $this->newIncident([
                'work_location_id' => $this->location->id,
                'type_of_incident' => $type,
            ]);

            $this->assertNull(
                $incident->fresh()->date_of_return
            );

            $this->assertNull(
                $incident->fresh()->working_days_lost
            );

            $this->assertSame(
                $this->location->id,
                $incident->fresh()->work_location_id
            );
        }

        $lta = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $this->assertSame(
            3,
            (int) $lta->fresh()->working_days_lost
        );

        $this->assertTrue(
            $lta->update([
                'type_of_incident' => 'MTA',
            ])
        );

        $this->assertNull(
            $lta->fresh()->date_of_return
        );

        $this->assertNull(
            $lta->fresh()->working_days_lost
        );

        $this->assertSame(
            $this->location->id,
            $lta->fresh()->work_location_id
        );

        $summary = $this->summary();

        $this->assertSame(3, $summary['total']);
        $this->assertSame(0, $summary['lta']);
        $this->assertSame(2, $summary['mta']);
        $this->assertSame(1, $summary['faa']);
        $this->assertSame(0, $summary['lost_days']);
    }

    /*
    |--------------------------------------------------------------------------
    | Location activity summary
    |--------------------------------------------------------------------------
    */

    public function test_summary_counts_only_own_linked_non_deleted_incidents_across_all_years(): void
    {
        $link = [
            'work_location_id' => $this->location->id,
        ];

        /*
         * Current-year LTA.
         */

        $this->newIncident($link);

        /*
         * Previous-year LTA.
         */

        $this->newIncident(array_merge($link, [
            'date_occurred' => '2025-12-01',
            'date_of_return' => '2025-12-08',
            'working_days_lost' => 4,
        ]));

        $this->newIncident(array_merge($link, [
            'type_of_incident' => 'MTA',
        ]));

        $this->newIncident(array_merge($link, [
            'type_of_incident' => 'FAA',
        ]));

        /*
         * Unlinked incident.
         */

        $this->newIncident([
            'working_days_lost' => 100,
        ]);

        /*
         * Soft-deleted incident.
         */

        $deleted = $this->newIncident(
            array_merge($link, [
                'working_days_lost' => 200,
            ])
        );

        DB::table('incidents')
            ->where('id', $deleted->id)
            ->update([
                'deleted_at' => now(),
            ]);

        /*
         * Foreign organization.
         */

        $this->actingAs($this->foreignOwner);

        $foreign = $this->newIncident([
            'user_id' => $this->foreignOwner->id,
            'work_location_id' => $this->foreignLocation->id,
            'working_days_lost' => 300,
        ]);

        /*
         * Deliberately inconsistent fixture.
         * Must never be exposed in our location summary.
         */

        DB::table('incidents')
            ->where('id', $foreign->id)
            ->update([
                'work_location_id' => $this->location->id,
            ]);

        $this->actingAs($this->owner);

        $summary = $this->summary();

        $this->assertNotNull($summary);

        $this->assertSame(4, $summary['total']);
        $this->assertSame(2, $summary['lta']);
        $this->assertSame(1, $summary['mta']);
        $this->assertSame(1, $summary['faa']);
        $this->assertSame(7, $summary['lost_days']);

        $this->assertNotEmpty(
            $summary['create_url']
        );

        parse_str(
            parse_url(
                $summary['view_url'],
                PHP_URL_QUERY
            ) ?? '',
            $query
        );

        $this->assertSame(
            'all',
            data_get(
                $query,
                'filters.godina_filter.value'
            )
        );

        $this->assertSame(
            'active',
            data_get(
                $query,
                'filters.status.value'
            )
        );

        $this->assertSame(
            (string) $this->location->id,
            data_get(
                $query,
                'filters.work_location_id.value'
            )
        );

        $this->assertNull(
            app(
                WorkLocationActivitySummaryService::class
            )->incidents($this->foreignLocation)
        );
    }

    public function test_summary_is_hidden_when_incident_module_is_disabled(): void
    {
        $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'work_locations' => ['view'],
            ]
        );

        /*
         * Verify access while the incident module
         * is enabled for the organization.
         */

        $this->actingAs($member);

        $this->assertTrue(
            WorkLocationResource::canViewAny()
        );

        $this->assertTrue(
            IncidentResource::canViewAny()
        );

        $summary = $this->summary();

        $this->assertNotNull($summary);

        $this->assertSame(
            1,
            $summary['total']
        );

        /*
         * Disable the incident module for the
         * test organization while preserving
         * access to work locations.
         */

        DB::table('users')
            ->where('id', $this->owner->id)
            ->update([
                'quick_actions' => json_encode([
                    'work_locations',
                ]),
            ]);

        $this->owner = $this->owner->fresh();

        $member = $member->fresh();

        $this->actingAs($member);

        $this->assertTrue(
            WorkLocationResource::canViewAny()
        );

        $this->assertFalse(
            $member->canAccessModule('incidents')
        );

        $this->assertFalse(
            IncidentResource::canViewAny()
        );

        $this->assertNull(
            $this->summary()
        );

        /*
         * Disabling the module must not delete
         * or modify existing incident records.
         */

        $this->assertDatabaseCount(
            'incidents',
            1
        );

        $this->assertDatabaseHas('incidents', [
            'user_id' => $this->owner->id,
            'work_location_id' => $this->location->id,
            'type_of_incident' => 'LTA',
            'working_days_lost' => 3,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Central table and Excel export
    |--------------------------------------------------------------------------
    */

    public function test_location_filter_and_export_include_all_years_and_only_own_records(): void
    {
        $current = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $previous = $this->newIncident([
            'work_location_id' => $this->location->id,
            'date_occurred' => '2025-12-01',
            'date_of_return' => '2025-12-08',
            'working_days_lost' => 4,
        ]);

        $unlinked = $this->newIncident();

        $deleted = $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        DB::table('incidents')
            ->where('id', $deleted->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $this->actingAs($this->foreignOwner);

        $foreign = $this->newIncident([
            'user_id' => $this->foreignOwner->id,
            'work_location_id' => $this->foreignLocation->id,
        ]);

        $this->actingAs($this->owner);

        Livewire::test(ListIncidents::class)

            ->filterTable(
                'status',
                'active'
            )

            ->filterTable(
                'godina_filter',
                'all'
            )

            ->filterTable(
                'work_location_id',
                (string) $this->location->id
            )

            ->assertCanSeeTableRecords([
                $current,
                $previous,
            ])

            ->assertCanNotSeeTableRecords([
                $unlinked,
                $deleted,
                $foreign,
            ]);

        $filters = [

            'status' => [
                'value' => 'active',
            ],

            'godina_filter' => [
                'value' => 'all',
            ],

            'work_location_id' => [
                'value' => (string) $this->location->id,
            ],
        ];

        $export = new IncidentsExport($filters);

        $this->assertEqualsCanonicalizing(
            [$current->id, $previous->id],
            $export->collection()->pluck('id')->all()
        );

        $this->assertCount(
            count($export->headings()),
            $export->map($current)
        );

        /*
         * Existing year filter must still work
         * together with the location filter.
         */

        $filters['godina_filter']['value'] = '2026';

        $yearExport = new IncidentsExport($filters);

        $this->assertSame(
            [$current->id],
            $yearExport->collection()->pluck('id')->all()
        );
    }

    public function test_invalid_or_unauthorized_location_filters_return_no_records(): void
    {
        $this->newIncident([
            'work_location_id' => $this->location->id,
        ]);

        $this->newIncident();

        foreach ([
            $this->foreignLocation->id,
            -1,
            0,
            999999,
            'invalid',
            ['invalid'],
        ] as $locationId) {

            $query = IncidentResource::applyWorkLocationFilter(
                IncidentResource::getEloquentQuery()
                    ->withoutTrashed(),
                $locationId
            );

            $this->assertSame(
                0,
                $query->count()
            );

            $export = new IncidentsExport([

                'status' => [
                    'value' => 'active',
                ],

                'work_location_id' => [
                    'value' => $locationId,
                ],
            ]);

            $this->assertCount(
                0,
                $export->collection()
            );
        }

        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'incidents' => ['view'],
                'work_locations' => [],
            ]
        );

        $this->actingAs($member);

        $this->assertFalse(
            WorkLocationResource::canViewAny()
        );

        $export = new IncidentsExport([

            'work_location_id' => [
                'value' => $this->location->id,
            ],
        ]);

        $this->assertCount(
            0,
            $export->collection()
        );

        /*
         * No location filter means normal access
         * to the organization's incident register.
         */

        $normalExport = new IncidentsExport();

        $this->assertCount(
            2,
            $normalExport->collection()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Livewire creation workflow
    |--------------------------------------------------------------------------
    */

    public function test_create_from_location_preserves_locked_context_and_calculates_lost_days(): void
    {
        Livewire::withQueryParams([
            'work_location_id' => $this->location->id,
        ])
            ->test(CreateIncident::class)

            ->assertSet(
                'validatedWorkLocationId',
                $this->location->id
            )

            ->fillForm([

                'location' => 'Livewire production area',

                'type_of_incident' => 'LTA',

                'permanent_or_temporary' => 'Permanent',

                'date_occurred' => '2026-12-07',

                'date_of_return' => '2026-12-11',

                'causes_of_injury' => 'Livewire test',
            ])

            ->call('create')

            ->assertHasNoFormErrors()

            ->assertRedirect(
                WorkLocationResource::getUrl(
                    'view',
                    [
                        'record' => $this->location,
                    ]
                )
            );

        $this->assertDatabaseHas('incidents', [

            'user_id' => $this->owner->id,

            'location' => 'Livewire production area',

            'type_of_incident' => 'LTA',

            'work_location_id' => $this->location->id,

            'working_days_lost' => 3,
        ]);

        $this->assertDatabaseCount(
            'incidents',
            1
        );
    }

    public function test_foreign_and_inactive_location_contexts_are_rejected(): void
    {
        Livewire::withQueryParams([
            'work_location_id' => $this->foreignLocation->id,
        ])
            ->test(CreateIncident::class)
            ->assertStatus(404);

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        Livewire::withQueryParams([
            'work_location_id' => $this->location->id,
        ])
            ->test(CreateIncident::class)
            ->assertStatus(404);

        $this->assertDatabaseCount(
            'incidents',
            0
        );
    }

    public function test_central_incident_creation_still_works_without_location(): void
    {
        Livewire::test(CreateIncident::class)

            ->assertSet(
                'validatedWorkLocationId',
                null
            )

            ->fillForm([

                'location' => 'Central incident register',

                'type_of_incident' => 'MTA',

                'permanent_or_temporary' => 'Temporary',

                'date_occurred' => '2026-12-07',
            ])

            ->call('create')

            ->assertHasNoFormErrors()

            ->assertRedirect(
                IncidentResource::getUrl('index')
            );

        $this->assertDatabaseHas('incidents', [

            'user_id' => $this->owner->id,

            'location' => 'Central incident register',

            'type_of_incident' => 'MTA',

            'permanent_or_temporary' => 'Temporary',

            'work_location_id' => null,

            'date_of_return' => null,

            'working_days_lost' => null,
        ]);
    }
}