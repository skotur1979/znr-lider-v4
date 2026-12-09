<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WorkLocation;
use App\Models\Employee;
use App\Models\Machine;
use App\Models\WorkLocationEmployee;
use App\Models\WorkLocationMachine;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Services\WorkLocationAssignmentService;
use App\Services\WorkLocationLifecycleService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class WorkLocationsIntegrityTest extends TestCase
{
    protected WorkLocationAssignmentService $assignments;

    protected WorkLocationLifecycleService $lifecycle;

    protected User $owner;

    /*
    |--------------------------------------------------------------------------
    | Isolated test environment
    |--------------------------------------------------------------------------
    */

    protected function setUp(): void
    {
        parent::setUp();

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

        $this->assignments = app(
            WorkLocationAssignmentService::class
        );

        $this->lifecycle = app(
            WorkLocationLifecycleService::class
        );

        $this->createSupportingTables();

        $this->runWorkLocationMigrations();

        $this->owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->createUser(
            2,
            'org_admin'
        );

        Auth::setUser($this->owner);
    }

    /*
    |--------------------------------------------------------------------------
    | Supporting test tables
    |--------------------------------------------------------------------------
    */

    protected function createSupportingTables(): void
    {
        Schema::create(
            'users',
            function (Blueprint $table): void {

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
            }
        );

        Schema::create(
            'activity_logs',
            function (Blueprint $table): void {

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
            }
        );

        Schema::create(
            'qr_codes',
            function (Blueprint $table): void {

                $table->id();
                $table->string('type')->nullable();
                $table->string('qrable_type')->nullable();
                $table->unsignedBigInteger('qrable_id')->nullable();
                $table->timestamps();
            }
        );

        foreach ($this->assignments->types() as $type) {

            $definition =
                $this->assignments->definition($type);

            $modelClass = $definition['model'];

            $tableName = (new $modelClass())->getTable();

            $titleColumn =
                $definition['title_column'] ?? 'name';

            $usesSoftDeletes = in_array(
                SoftDeletes::class,
                class_uses_recursive($modelClass),
                true
            );

            Schema::create(
                $tableName,
                function (Blueprint $table) use (
                    $titleColumn,
                    $usesSoftDeletes,
                    $type
                ): void {

                    $table->id();

                    $table->foreignId('user_id')
                        ->constrained('users');

                    $table->string($titleColumn);

                    if ($type === 'fires') {

                        $table->string('serial_label_number')
                            ->nullable();

                        $table->string('place')
                            ->nullable();
                    }

                    if ($type === 'documentation') {

                        $table->json('prilozi')
                            ->nullable();
                    }

                    $table->timestamps();

                    if ($usesSoftDeletes) {
                        $table->softDeletes();
                    }
                }
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Run actual WorkLocation migrations
    |--------------------------------------------------------------------------
    */

    protected function runWorkLocationMigrations(): void
    {
        $migrations = [

            '2026_12_08_170000_create_work_locations_table.php',

            '2026_12_08_200000_create_work_location_assignments_tables.php',

            '2026_12_08_213000_create_remaining_work_location_assignments_tables.php',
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

            'quick_actions' => json_encode(
                array_merge(
                    ['work_locations'],
                    $this->assignments->types()
                )
            ),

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
        string $type = WorkLocation::TYPE_SITE,
        int $ownerId = 1
    ): WorkLocation {

        $id = DB::table('work_locations')->insertGetId([

            'user_id' => $ownerId,

            'name' => $name,

            'type' => $type,

            'status' => WorkLocation::STATUS_ACTIVE,

            'start_date' =>
                $type === WorkLocation::TYPE_SITE
                    ? null
                    : today()->subDays(5)->toDateString(),

            'planned_end_date' =>
                $type === WorkLocation::TYPE_SITE
                    ? null
                    : today()->addDays(5)->toDateString(),

            'created_at' => now(),

            'updated_at' => now(),
        ]);

        return WorkLocation::query()->findOrFail($id);
    }

    protected function createResource(
        string $type,
        int $ownerId = 1
    ): Model {

        $definition =
            $this->assignments->definition($type);

        $modelClass = $definition['model'];

        $tableName = (new $modelClass())->getTable();

        $titleColumn =
            $definition['title_column'] ?? 'name';

        $id = DB::table($tableName)->insertGetId([

            'user_id' => $ownerId,

            $titleColumn => 'Test resource ' . $type,

            'created_at' => now(),

            'updated_at' => now(),
        ]);

        return $modelClass::query()->findOrFail($id);
    }

    public static function moduleTypes(): array
    {
        return [
            'employees' => ['employees'],
            'machines' => ['machines'],
            'fires' => ['fires'],
            'chemicals' => ['chemicals'],
            'first_aid' => ['first_aid'],
            'miscellaneous' => ['miscellaneous'],
            'documentation' => ['documentation'],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Resource deletion - all seven modules
    |--------------------------------------------------------------------------
    */

    #[DataProvider('moduleTypes')]
    public function test_resource_deletion_closes_assignments_and_preserves_history(
        string $type
    ): void {

        $location = $this->createLocation('Location A');

        $resource = $this->createResource($type);

        $definition =
            $this->assignments->definition($type);

        $assignmentClass = $definition['assignment'];

        $resourceId = $resource->getKey();

        $this->assertSame(
            1,
            $this->assignments->assign(
                $location,
                $type,
                [$resourceId]
            )
        );

        $assignment = $assignmentClass::query()
            ->where('work_location_id', $location->id)
            ->open()
            ->firstOrFail();

        $originalName =
            $assignment->{$definition['name_key']};

        $this->assertNotEmpty($originalName);

        $this->assertTrue(
            (bool) $resource->delete()
        );

        $assignment->refresh();

        $this->assertFalse(
            $assignment->isOpen()
        );

        $this->assertNotNull(
            $assignment->ended_at
        );

        $this->assertSame(
            'resource_deleted',
            $assignment->end_reason
        );

        $this->assertSame(
            1,
            (int) $assignment->ended_by_user_id
        );

        $this->assertSame(
            (int) $resourceId,
            (int) $assignment->{$definition['snapshot_key']}
        );

        $this->assertSame(
            $originalName,
            $assignment->{$definition['name_key']}
        );

        $this->assertNull(
            $assignment->active_marker
        );

        if (
            in_array(
                SoftDeletes::class,
                class_uses_recursive($resource),
                true
            )
        ) {

            $this->assertTrue($resource->trashed());

            $this->assertTrue(
                (bool) $resource->restore()
            );

            $this->assertFalse(
                $assignment->fresh()->isOpen()
            );

            $this->assertSame(
                1,
                $this->assignments->assign(
                    $location,
                    $type,
                    [$resourceId]
                )
            );

            $this->assertSame(
                2,
                $assignmentClass::query()
                    ->where(
                        $definition['snapshot_key'],
                        $resourceId
                    )
                    ->count()
            );

        } else {

            $this->assertNull(
                $assignment->{$definition['foreign_key']}
            );

            $this->assertFalse(
                DB::table($resource->getTable())
                    ->where('id', $resourceId)
                    ->exists()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Multiple employee locations
    |--------------------------------------------------------------------------
    */

    public function test_employee_can_have_multiple_locations(): void
    {
        $first = $this->createLocation('Location A');

        $second = $this->createLocation('Location B');

        $employee = $this->createResource('employees');

        $this->assignments->assign(
            $first,
            'employees',
            [$employee->id]
        );

        $this->assignments->assign(
            $second,
            'employees',
            [$employee->id]
        );

        $this->assertSame(
            2,
            WorkLocationEmployee::query()
                ->where('employee_id', $employee->id)
                ->open()
                ->count()
        );

        $employee->delete();

        $this->assertSame(
            0,
            WorkLocationEmployee::query()
                ->where('employee_id_snapshot', $employee->id)
                ->open()
                ->count()
        );

        $this->assertSame(
            2,
            WorkLocationEmployee::query()
                ->where('employee_id_snapshot', $employee->id)
                ->ended()
                ->count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Single active machine location
    |--------------------------------------------------------------------------
    */

    public function test_machine_cannot_have_two_active_locations(): void
    {
        $first = $this->createLocation('Location A');

        $second = $this->createLocation('Location B');

        $machine = $this->createResource('machines');

        $this->assignments->assign(
            $first,
            'machines',
            [$machine->id]
        );

        try {

            $this->assignments->assign(
                $second,
                'machines',
                [$machine->id]
            );

            $this->fail(
                'Duplicate active machine assignment accepted.'
            );

        } catch (ValidationException $exception) {

            $this->assertSame(
                1,
                WorkLocationMachine::query()
                    ->where('machine_id', $machine->id)
                    ->open()
                    ->count()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant isolation
    |--------------------------------------------------------------------------
    */

    public function test_foreign_resource_is_rejected_and_batch_is_rolled_back(): void
    {
        $location = $this->createLocation('Own location');

        $ownEmployee =
            $this->createResource('employees', 1);

        $foreignEmployee =
            $this->createResource('employees', 2);

        try {

            $this->assignments->assign(
                $location,
                'employees',
                [
                    $ownEmployee->id,
                    $foreignEmployee->id,
                ]
            );

            $this->fail(
                'Foreign resource assignment accepted.'
            );

        } catch (ValidationException $exception) {

            $this->assertSame(
                0,
                WorkLocationEmployee::query()->count()
            );
        }
    }

    public function test_foreign_location_cannot_be_accessed(): void
    {
        $foreignLocation =
            $this->createLocation(
                'Foreign location',
                WorkLocation::TYPE_SITE,
                2
            );

        $this->assertFalse(
            WorkLocationResource::canView($foreignLocation)
        );

        $this->assertFalse(
            WorkLocationResource::canEdit($foreignLocation)
        );

        $this->assertFalse(
            WorkLocationResource::canDelete($foreignLocation)
        );

        $this->assertFalse(
            WorkLocationResource::getRecordRouteBindingEloquentQuery()
                ->whereKey($foreignLocation->id)
                ->exists()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Location lifecycle
    |--------------------------------------------------------------------------
    */

    public function test_completion_archive_and_deletion_preserve_history(): void
    {
        $location = $this->createLocation(
            'Construction site',
            WorkLocation::TYPE_CONSTRUCTION_SITE
        );

        $employee = $this->createResource('employees');

        $machine = $this->createResource('machines');

        $this->assignments->assign(
            $location,
            'employees',
            [$employee->id]
        );

        $this->assignments->assign(
            $location,
            'machines',
            [$machine->id]
        );

        $this->assertSame(
            2,
            $this->lifecycle->complete(
                $location,
                today()->toDateString()
            )
        );

        $location->refresh();

        $this->assertSame(
            WorkLocation::STATUS_COMPLETED,
            $location->status
        );

        $this->assertFalse(
            $location->hasOpenAssignments()
        );

        $this->assertTrue(
            $location->hasAssignmentHistory()
        );

        $this->lifecycle->archive($location);

        $location->refresh();

        $this->assertTrue(
            $location->isArchived()
        );

        $this->assertSame(
            WorkLocation::STATUS_COMPLETED,
            $location->status
        );

        $this->assertSame(
            0,
            $this->lifecycle->deleteLocation($location)
        );

        $deleted = WorkLocation::withTrashed()
            ->findOrFail($location->id);

        $this->assertTrue($deleted->trashed());

        $this->assertTrue(
            $deleted->hasAssignmentHistory()
        );

        $this->assertFalse(
            $deleted->hasOpenAssignments()
        );

        $this->assertNotNull(
            $deleted->actual_end_date
        );

        $this->assertNotNull(
            $deleted->archived_at
        );

        $this->assertTrue(
            Employee::query()
                ->whereKey($employee->id)
                ->exists()
        );

        $this->assertTrue(
            Machine::query()
                ->whereKey($machine->id)
                ->exists()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Restricted user deletion and rollback
    |--------------------------------------------------------------------------
    */

    public function test_location_deletion_rolls_back_when_resource_permission_is_missing(): void
    {
        $location = $this->createLocation('Location A');

        $employee = $this->createResource('employees');

        $machine = $this->createResource('machines');

        $this->assignments->assign(
            $location,
            'employees',
            [$employee->id]
        );

        $this->assignments->assign(
            $location,
            'machines',
            [$machine->id]
        );

        $subuser = $this->createUser(
            3,
            'org_user',
            1,
            [

                'work_locations' => [
                    'view',
                    'delete',
                ],

                'employees' => [
                    'view',
                    'update',
                ],

                'machines' => [
                    'view',
                ],
            ]
        );

        Auth::setUser($subuser);

        $this->assertTrue(
            WorkLocationResource::canDelete($location)
        );

        try {

            $this->lifecycle->deleteLocation($location);

            $this->fail(
                'Deletion bypassed resource permissions.'
            );

        } catch (HttpExceptionInterface $exception) {

            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }

        $this->assertTrue(
            WorkLocation::query()
                ->whereKey($location->id)
                ->exists()
        );

        $this->assertSame(
            1,
            WorkLocationEmployee::query()
                ->where('work_location_id', $location->id)
                ->open()
                ->count()
        );

        $this->assertSame(
            1,
            WorkLocationMachine::query()
                ->where('work_location_id', $location->id)
                ->open()
                ->count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Observer failure inside database transaction
    |--------------------------------------------------------------------------
    */

    public function test_transaction_rolls_back_resource_deletion_if_observer_fails(): void
    {
        $location = $this->createLocation('Location A');

        $employee = $this->createResource('employees');

        $this->assignments->assign(
            $location,
            'employees',
            [$employee->id]
        );

        DB::unprepared("
            CREATE TRIGGER test_fail_assignment_closure
            BEFORE UPDATE ON work_location_employees
            WHEN NEW.end_reason = 'resource_deleted'
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'TEST_FORCED_ASSIGNMENT_FAILURE'
                );
            END;
        ");

        try {

            $employee->delete();

            $this->fail(
                'Expected assignment closure failure.'
            );

        } catch (QueryException $exception) {

            $this->assertStringContainsString(
                'TEST_FORCED_ASSIGNMENT_FAILURE',
                $exception->getMessage()
            );
        }

        $this->assertTrue(
            Employee::query()
                ->whereKey($employee->id)
                ->exists()
        );

        $this->assertSame(
            1,
            WorkLocationEmployee::query()
                ->where('employee_id', $employee->id)
                ->open()
                ->count()
        );
    }

        /*
    |--------------------------------------------------------------------------
    | Cancelled resource deletion
    |--------------------------------------------------------------------------
    */

    public function test_cancelled_resource_deletion_preserves_active_assignments(): void
    {
        $location = $this->createLocation(
            'Location A'
        );

        $employee = $this->createResource(
            'employees'
        );

        $this->assignments->assign(
            $location,
            'employees',
            [$employee->id]
        );

        $assignment = WorkLocationEmployee::query()
            ->where(
                'employee_id',
                $employee->id
            )
            ->open()
            ->firstOrFail();

        $before = $assignment->getAttributes();

        /*
         * Simuliramo otkazivanje brisanja nakon
         * izvršavanja postojeceg Observera.
         */

        Employee::deleting(
            static fn (Employee $record): bool =>
                false
        );

        $this->assertFalse(
            $employee->delete()
        );

        $this->assertTrue(
            Employee::query()
                ->whereKey($employee->id)
                ->exists()
        );

        $assignment->refresh();

        $this->assertTrue(
            $assignment->isOpen()
        );

        $this->assertNull(
            $assignment->ended_at
        );

        $this->assertSame(
            $before,
            $assignment->getAttributes()
        );
    }
}