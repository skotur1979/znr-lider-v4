<?php

namespace Tests\Feature;

use App\Exports\WorkPermitsExport;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Filament\Resources\WorkPermits\Pages\CreateWorkPermit;
use App\Filament\Resources\WorkPermits\Pages\ListWorkPermits;
use App\Filament\Resources\WorkPermits\WorkPermitResource;
use App\Models\User;
use App\Models\WorkLocation;
use App\Models\WorkPermit;
use App\Services\FormVersionService;
use App\Services\WorkLocationActivitySummaryService;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class WorkPermitLocationIntegrityTest extends TestCase
{
    protected User $owner;

    protected User $foreignOwner;

    protected WorkLocation $location;

    protected WorkLocation $foreignLocation;

    protected int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Isolated test environment.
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

        Storage::fake('local');
        Storage::fake('public');

        Mail::fake();

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );

        $this->travelTo(
            now()->setDate(2026, 12, 12)->setTime(12, 0)
        );

        $this->createSupportingTables();

        $this->runWorkPermitMigrations();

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
    }

    /*
    |--------------------------------------------------------------------------
    | Actual migrations
    |--------------------------------------------------------------------------
    */

    protected function runWorkPermitMigrations(): void
    {
        $migrations = [

            '2026_03_30_191321_create_work_permits_table.php',

            '2026_06_29_181839_add_form_version_to_work_permits_table.php',

            '2026_11_15_131606_harden_work_permits_user_foreign_key.php',

            '2026_11_15_132425_add_unique_permit_number_per_owner_to_work_permits.php',

            '2026_12_08_170000_create_work_locations_table.php',
        ];

        foreach ($migrations as $filename) {

            $migration = require database_path(
                'migrations/' . $filename
            );

            $migration->up();
        }

        /*
         * SQLite equivalent of:
         *
         * 2026_11_15_134550_harden_required_fields_on_work_permits_table.php
         *
         * The original migration uses MariaDB-specific
         * ALTER TABLE MODIFY syntax.
         */

        Schema::table('work_permits', function (Blueprint $table): void {

            $table->string('permit_number')
                ->nullable(false)
                ->change();

            $table->date('issue_date')
                ->nullable(false)
                ->change();
        });

        /*
         * Execute the actual new location migration.
         */

        (require database_path(
            'migrations/2026_12_12_160000_add_work_location_id_to_work_permits_table.php'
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
                'work_permits',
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

    protected function permitData(
        array $overrides = []
    ): array {

        return array_replace([

            'user_id' => $this->owner->id,

            'permit_number' =>
                sprintf(
                    '%02d/%d',
                    ++$this->sequence,
                    now()->year
                ),

            'issue_date' =>
                today()->toDateString(),

            'valid_from' =>
                now()->subHour()->toDateTimeString(),

            'valid_until' =>
                now()->addHours(2)->toDateTimeString(),

            'work_types' => ['hot_work'],

            'work_description' =>
                'Test work permit',

            'works_finished' => false,

            'work_location_id' => null,

        ], $overrides);
    }

    protected function newPermit(
        array $overrides = []
    ): WorkPermit {

        return WorkPermit::query()->create(
            $this->permitData($overrides)
        );
    }

    protected function assertValidationRejected(
        callable $callback,
        string $field
    ): void {

        try {

            $callback();

            $this->fail(
                'Invalid work permit data was accepted.'
            );

        } catch (ValidationException $exception) {

            $this->assertArrayHasKey(
                $field,
                $exception->errors()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Work location integrity
    |--------------------------------------------------------------------------
    */

    public function test_work_permit_can_be_saved_without_location(): void
    {
        $permit = $this->newPermit();

        $this->assertNotNull($permit->id);

        $this->assertNull(
            $permit->fresh()->work_location_id
        );

        $this->assertSame(
            FormVersionService::currentWorkPermit(),
            $permit->fresh()->form_version
        );

        $this->assertDatabaseCount(
            'work_permits',
            1
        );
    }

    public function test_work_permit_can_be_linked_to_own_location(): void
    {
        $permit = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        $this->assertSame(
            $this->location->id,
            $permit->fresh()->work_location_id
        );

        $this->assertSame(
            $this->location->id,
            $permit->fresh()->workLocation->id
        );

        $this->assertSame(
            $this->owner->id,
            $permit->fresh()->user_id
        );

        $this->assertDatabaseCount(
            'work_permits',
            1
        );
    }

    public function test_foreign_location_is_rejected_on_create_and_update(): void
    {
        $this->assertValidationRejected(
            fn () => $this->newPermit([
                'work_location_id' => $this->foreignLocation->id,
            ]),
            'data.work_location_id'
        );

        $this->assertDatabaseCount(
            'work_permits',
            0
        );

        $permit = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        $this->assertValidationRejected(
            fn () => $permit->update([
                'work_location_id' => $this->foreignLocation->id,
            ]),
            'data.work_location_id'
        );

        $this->assertSame(
            $this->location->id,
            $permit->fresh()->work_location_id
        );
    }

    public function test_invalid_location_ids_are_rejected(): void
    {
        foreach ([-1, 0, 999999, 'invalid'] as $locationId) {

            $this->assertValidationRejected(
                fn () => $this->newPermit([
                    'work_location_id' => $locationId,
                ]),
                'data.work_location_id'
            );
        }

        $this->assertDatabaseCount(
            'work_permits',
            0
        );
    }

    public function test_inactive_location_cannot_receive_new_permit(): void
    {
        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        $this->assertValidationRejected(
            fn () => $this->newPermit([
                'work_location_id' => $this->location->id,
            ]),
            'data.work_location_id'
        );

        $this->assertDatabaseCount(
            'work_permits',
            0
        );
    }

    public function test_existing_permit_can_be_extended_after_location_deactivation(): void
    {
        $permit = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        $this->assertTrue(
            $permit->update([

                'extension_valid_from' =>
                    now()->addHours(2)->toDateTimeString(),

                'extension_valid_until' =>
                    now()->addHours(4)->toDateTimeString(),

                'extension_approver_name' =>
                    'Test approver',

                'extension_approver_signature' =>
                    'Test signature',
            ])
        );

        $permit->refresh();

        $this->assertSame(
            $this->location->id,
            $permit->work_location_id
        );

        $this->assertSame(
            'Test approver',
            $permit->extension_approver_name
        );

        $this->assertSame(
            'Test signature',
            $permit->extension_approver_signature
        );

        $this->assertTrue(
            $permit->extension_valid_until->eq(
                now()->addHours(4)
            )
        );
    }

    public function test_deleted_location_preserves_permit_history(): void
    {
        $permit = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $permit->refresh();

        $this->assertSame(
            $this->location->id,
            $permit->work_location_id
        );

        $this->assertTrue(
            $permit->workLocation->trashed()
        );

        $this->assertTrue(
            $permit->update([
                'works_finished' => true,
            ])
        );

        $this->assertTrue(
            $permit->fresh()->works_finished
        );
    }

    public function test_user_without_location_permission_can_continue_existing_workflow(): void
    {
        $permit = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'work_locations' => [],
            ]
        );

        $this->actingAs($member);

        $this->assertFalse(
            WorkLocationResource::canViewAny()
        );

        $this->assertTrue(
            WorkPermitResource::canEdit($permit)
        );

        $this->assertTrue(
            $permit->update([
                'works_finished' => true,
            ])
        );

        $this->assertSame(
            $this->location->id,
            $permit->fresh()->work_location_id
        );

        $this->assertValidationRejected(
            fn () => $permit->fresh()->update([
                'work_location_id' => null,
            ]),
            'data.work_location_id'
        );

        $this->assertValidationRejected(
            fn () => $this->newPermit([
                'work_location_id' => $this->location->id,
            ]),
            'data.work_location_id'
        );

        $this->assertNull(
            app(
                WorkLocationActivitySummaryService::class
            )->workPermits($this->location)
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Existing permit business rules
    |--------------------------------------------------------------------------
    */

    public function test_existing_date_validation_remains_active(): void
    {
        $cases = [

            [
                [
                    'valid_until' =>
                        now()->subHours(2)->toDateTimeString(),
                ],
                'valid_until',
            ],

            [
                [
                    'issue_date' =>
                        today()->addDay()->toDateString(),
                ],
                'issue_date',
            ],

            [
                [
                    'extension_valid_from' =>
                        now()->addHours(4)->toDateTimeString(),

                    'extension_valid_until' =>
                        now()->addHours(3)->toDateTimeString(),
                ],
                'extension_valid_until',
            ],

            [
                [
                    'extension_valid_from' =>
                        now()->subHours(3)->toDateTimeString(),

                    'extension_valid_until' =>
                        now()->addHours(4)->toDateTimeString(),
                ],
                'extension_valid_from',
            ],

            [
                [
                    'extension_valid_from' =>
                        now()->toDateTimeString(),

                    'extension_valid_until' =>
                        now()->addHour()->toDateTimeString(),
                ],
                'extension_valid_until',
            ],

            [
                [
                    'verification_time' => '25:30',
                ],
                'verification_time',
            ],

            [
                [
                    'verification_time' => '14:30',
                    'verification_date' => null,
                ],
                'verification_date',
            ],
        ];

        foreach ($cases as [$overrides, $field]) {

            $this->assertValidationRejected(
                fn () => $this->newPermit(
                    array_merge(
                        $overrides,
                        [
                            'work_location_id' =>
                                $this->location->id,
                        ]
                    )
                ),
                $field
            );
        }

        $this->assertDatabaseCount(
            'work_permits',
            0
        );

        $this->assertSame(
            0,
            DB::connection()->transactionLevel()
        );
    }

    public function test_permit_number_remains_unique_per_organization(): void
    {
        $permit = $this->newPermit([
            'permit_number' => '01/2026',
            'work_location_id' => $this->location->id,
        ]);

        /*
         * The same number is valid in another
         * organization.
         */

        $this->actingAs($this->foreignOwner);

        $foreign = $this->newPermit([
            'user_id' => $this->foreignOwner->id,
            'permit_number' => '01/2026',
            'work_location_id' => $this->foreignLocation->id,
        ]);

        $this->assertNotSame(
            $permit->id,
            $foreign->id
        );

        $this->actingAs($this->owner);

        $this->assertSame(
            '02/2026',
            WorkPermitResource::generateNextPermitNumber()
        );

        /*
         * Duplicate number inside the same
         * organization must be rejected.
         */

        $this->expectException(
            QueryException::class
        );

        $this->newPermit([
            'permit_number' => '01/2026',
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | Activity summary
    |--------------------------------------------------------------------------
    */

    public function test_summary_handles_permit_validity_and_extensions(): void
    {
        $link = [
            'work_location_id' => $this->location->id,
        ];

        /*
         * 1. Currently valid original permit.
         */

        $this->newPermit($link);

        /*
         * 2. Original expired, extension valid.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' =>
                now()->subHours(5)->toDateTimeString(),

            'valid_until' =>
                now()->subHours(2)->toDateTimeString(),

            'extension_valid_from' =>
                now()->subHour()->toDateTimeString(),

            'extension_valid_until' =>
                now()->addHours(2)->toDateTimeString(),
        ]));

        /*
         * 3. Gap between original permit and extension.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' =>
                now()->subHours(5)->toDateTimeString(),

            'valid_until' =>
                now()->subHours(2)->toDateTimeString(),

            'extension_valid_from' =>
                now()->addHour()->toDateTimeString(),

            'extension_valid_until' =>
                now()->addHours(4)->toDateTimeString(),
        ]));

        /*
         * 4. Future original permit.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' =>
                now()->addHour()->toDateTimeString(),

            'valid_until' =>
                now()->addHours(4)->toDateTimeString(),
        ]));

        /*
         * 5. Expired permit.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' =>
                now()->subHours(5)->toDateTimeString(),

            'valid_until' =>
                now()->subHour()->toDateTimeString(),
        ]));

        /*
         * 6. Completed works.
         */

        $this->newPermit(array_merge($link, [

            'works_finished' => true,
        ]));

        /*
         * 7. Missing validity dates.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' => null,
            'valid_until' => null,
            'works_finished' => null,
        ]));

        /*
         * 8. Incomplete extension.
         */

        $this->newPermit(array_merge($link, [

            'valid_from' =>
                now()->subHours(5)->toDateTimeString(),

            'valid_until' =>
                now()->subHour()->toDateTimeString(),

            'extension_valid_from' => null,

            'extension_valid_until' =>
                now()->addHours(3)->toDateTimeString(),
        ]));

        $summary = app(
            WorkLocationActivitySummaryService::class
        )->workPermits($this->location);

        $this->assertNotNull($summary);

        $this->assertSame(8, $summary['total']);

        $this->assertSame(2, $summary['valid']);

        $this->assertSame(1, $summary['expired']);

        $this->assertSame(1, $summary['completed']);

        $this->assertSame(2, $summary['pending']);

        $this->assertSame(2, $summary['undefined']);

        $this->assertNotEmpty(
            $summary['view_url']
        );

        $this->assertNotEmpty(
            $summary['create_url']
        );
    }

    public function test_summary_excludes_deleted_unlinked_and_foreign_records(): void
    {
        $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        $this->newPermit();

        $deleted = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        DB::table('work_permits')
            ->where('id', $deleted->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $this->actingAs($this->foreignOwner);

        $foreign = $this->newPermit([
            'user_id' => $this->foreignOwner->id,
            'work_location_id' => $this->foreignLocation->id,
        ]);

        /*
         * Deliberately inconsistent fixture.
         * The summary must not expose this record.
         */

        DB::table('work_permits')
            ->where('id', $foreign->id)
            ->update([
                'work_location_id' => $this->location->id,
            ]);

        $this->actingAs($this->owner);

        $service = app(
            WorkLocationActivitySummaryService::class
        );

        $summary = $service->workPermits(
            $this->location
        );

        $this->assertSame(
            1,
            $summary['total']
        );

        $this->assertSame(
            1,
            $summary['valid']
        );

        $this->assertNull(
            $service->workPermits(
                $this->foreignLocation
            )
        );

        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
            ]);

        $inactiveSummary = $service->workPermits(
            $this->location->fresh()
        );

        $this->assertSame(
            1,
            $inactiveSummary['total']
        );

        $this->assertNull(
            $inactiveSummary['create_url']
        );

        $this->assertNotEmpty(
            $inactiveSummary['view_url']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Livewire and central module
    |--------------------------------------------------------------------------
    */

    public function test_create_from_location_uses_locked_location_context(): void
    {
        Livewire::withQueryParams([
            'work_location_id' => $this->location->id,
        ])
            ->test(CreateWorkPermit::class)
            ->assertSet(
                'validatedWorkLocationId',
                $this->location->id
            )
            ->fillForm([
                'permit_number' => 'LIVEWIRE-01/2026',

                'form_version' =>
                    FormVersionService::currentWorkPermit(),

                'issue_date' =>
                    today()->toDateString(),

                'work_description' =>
                    'Livewire location permit',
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

        $this->assertDatabaseHas('work_permits', [

            'permit_number' => 'LIVEWIRE-01/2026',

            'user_id' => $this->owner->id,

            'work_location_id' => $this->location->id,
        ]);

        $this->assertDatabaseCount(
            'work_permits',
            1
        );
    }

    public function test_foreign_location_context_is_rejected(): void
    {
        Livewire::withQueryParams([
            'work_location_id' => $this->foreignLocation->id,
        ])
            ->test(CreateWorkPermit::class)
            ->assertStatus(404);

        $this->assertDatabaseCount(
            'work_permits',
            0
        );
    }

    public function test_location_filter_and_export_are_tenant_scoped(): void
    {
        $linked = $this->newPermit([
            'work_location_id' => $this->location->id,
        ]);

        $unlinked = $this->newPermit();

        $this->actingAs($this->foreignOwner);

        $foreign = $this->newPermit([
            'user_id' => $this->foreignOwner->id,
            'work_location_id' => $this->foreignLocation->id,
        ]);

        $this->actingAs($this->owner);

        Livewire::test(ListWorkPermits::class)

            ->filterTable(
                'status',
                'active'
            )

            ->filterTable(
                'work_location_id',
                (string) $this->location->id
            )

            ->assertCanSeeTableRecords([
                $linked,
            ])

            ->assertCanNotSeeTableRecords([
                $unlinked,
                $foreign,
            ]);

        /*
         * Explicitly supplied export IDs must
         * still respect organization ownership.
         */

        $export = new WorkPermitsExport([
            $linked->id,
            $foreign->id,
        ]);

        $ids = $export->collection()
            ->pluck('id')
            ->all();

        $this->assertSame(
            [$linked->id],
            $ids
        );

        $this->assertCount(
            count($export->headings()),
            $export->map($linked)
        );
    }
}