<?php

namespace Tests\Feature;

use App\Filament\Pages\ActionPlan;
use App\Models\User;
use App\Services\ActionPlanService;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ActionPlanIntegrityTest extends TestCase
{
    private ActionPlanService $service;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Zaštita stvarne baze podataka.
         */
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database')
                !== ':memory:'
            || filled(
                config('database.connections.sqlite.url')
            )
        ) {
            throw new RuntimeException(
                'Unsafe test database configuration.'
            );
        }

        if (
            DB::connection()->getDriverName()
                !== 'sqlite'
        ) {
            throw new RuntimeException(
                'SQLite is required.'
            );
        }

        $database = collect(
            DB::select('PRAGMA database_list')
        )->firstWhere(
            'name',
            'main'
        );

        if (
            ! $database
            || $database->file !== ''
        ) {
            throw new RuntimeException(
                'In-memory SQLite is required.'
            );
        }

        Carbon::setTestNow(
            Carbon::parse(
                '2026-12-22 12:00:00',
                'Europe/Zagreb'
            )
        );

        Filament::setCurrentPanel(
            Filament::getPanel('admin')
        );

        session()->start();

        $this->createTables();

        $owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->createUser(
            2,
            'org_admin'
        );

        $this->createUser(
            3,
            'org_user',
            1,
            [
                'observations' => ['view'],
                'inspections' => ['view'],
                'work_locations' => ['view'],
            ]
        );

        Auth::setUser($owner);

        $this->service =
            app(ActionPlanService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function createTables(): void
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
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'work_locations',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('name');
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'work_tasks',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger(
                    'created_by_user_id'
                )->nullable();

                $table->boolean(
                    'is_shared_with_organization'
                )->default(false);

                $table->string('title');
                $table->text('description')->nullable();
                $table->date('due_date');
                $table->boolean('is_done')->default(false);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
            }
        );

        Schema::create(
            'observations',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'user_id'
                )->nullable();

                $table->unsignedBigInteger(
                    'work_location_id'
                )->nullable();

                $table->unsignedBigInteger(
                    'responsible_user_id'
                )->nullable();

                $table->string('observation_type');
                $table->string('priority')->nullable();
                $table->date('incident_date');
                $table->string('location');
                $table->text('item');
                $table->text('action')->nullable();
                $table->string('responsible')->nullable();
                $table->date('target_date')->nullable();
                $table->string('status');
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'inspections',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');

                $table->unsignedBigInteger(
                    'work_location_id'
                )->nullable();

                $table->string('number');
                $table->string('inspection_type');
                $table->string('title')->nullable();
                $table->string('location')->nullable();
                $table->date('performed_at')->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'inspection_findings',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'inspection_id'
                );

                $table->unsignedBigInteger(
                    'observation_id'
                )->nullable();

                $table->string('title');
                $table->text('description')->nullable();
                $table->string('finding_status')->default('noncompliance');
                $table->string('workflow_status')->default('open');
                $table->boolean('action_required')->default(true);
                $table->string('responsible_person')->nullable();
                $table->date('due_date')->nullable();
                $table->timestamp('resolved_at')->nullable();
                $table->timestamps();
            }
        );
    }

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'name' => 'Test korisnik ' . $id,
            'email' => 'test' . $id . '@example.test',
            'organization_name' =>
                'Test organizacija ' . ($parentId ?? $id),

            'role' => $role,

            'parent_user_id' => $parentId,

            'is_active' => true,

            'quick_actions' => json_encode([
                'observations',
                'inspections',
                'work_tasks',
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

    private function observation(
        array $overrides = []
    ): int {
        return DB::table(
            'observations'
        )->insertGetId(
            array_replace([
                'user_id' => 1,

                'observation_type' =>
                    'Negative Observation',

                'incident_date' => '2026-12-18',

                'location' => 'Hala 1',

                'item' => 'Test zapažanje',

                'action' => 'Test korektivna radnja',

                'responsible' => 'Voditelj proizvodnje',

                'priority' => 'high',

                'target_date' => '2026-12-20',

                'status' => 'Not started',

                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );
    }

    private function inspection(
        array $overrides = []
    ): int {
        return DB::table(
            'inspections'
        )->insertGetId(
            array_replace([
                'user_id' => 1,

                'number' => 'TEST-NADZOR',

                'inspection_type' => 'general',

                'title' => 'Test nadzor',

                'location' => 'Hala 1',

                'performed_at' => '2026-12-18',

                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );
    }

    private function finding(
        int $inspectionId,
        array $overrides = []
    ): int {
        return DB::table(
            'inspection_findings'
        )->insertGetId(
            array_replace([
                'inspection_id' => $inspectionId,

                'title' => 'Test nalaz',

                'description' =>
                    'Test aktivnost iz nadzora',

                'finding_status' =>
                    'noncompliance',

                'workflow_status' =>
                    'open',

                'action_required' =>
                    true,

                'due_date' =>
                    '2026-12-28',

                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );
    }

    private function task(
        array $overrides = []
    ): int {
        return DB::table(
            'work_tasks'
        )->insertGetId(
            array_replace([
                'user_id' => 1,

                'created_by_user_id' => 1,

                'is_shared_with_organization' => false,

                'title' => 'Test radni zadatak',

                'due_date' => '2027-02-01',

                'is_done' => false,

                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );
    }

    public function test_combines_all_supported_sources(): void
    {
        $observation = $this->observation();

        $inspection = $this->inspection();

        $finding = $this->finding(
            $inspection
        );

        $fiveS = $this->inspection([
            'inspection_type' => 'five_s',
        ]);

        $fiveSFinding =
            $this->finding($fiveS);

        $task = $this->task();

        $rows = $this->service->rows();

        $this->assertCount(4, $rows);

        $this->assertTrue(
            $rows->has(
                'observation-' . $observation
            )
        );

        $this->assertTrue(
            $rows->has(
                'inspection-finding-' . $finding
            )
        );

        $this->assertSame(
            ['five_s'],
            $rows->get(
                'inspection-finding-' . $fiveSFinding
            )['source_keys']
        );

        $this->assertTrue(
            $rows->has('work-task-' . $task)
        );
    }

    public function test_positive_and_archived_observations_are_excluded(): void
    {
        $this->observation([
            'observation_type' =>
                'Positive Observation',
        ]);

        $this->observation([
            'deleted_at' => now(),
        ]);

        $valid = $this->observation([
            'observation_type' => 'Near Miss',
        ]);

        $rows = $this->service->rows();

        $this->assertCount(1, $rows);

        $this->assertTrue(
            $rows->has(
                'observation-' . $valid
            )
        );
    }

    public function test_findings_not_requiring_actions_are_excluded(): void
    {
        $inspection = $this->inspection();

        $this->finding(
            $inspection,
            [
                'action_required' => false,
            ]
        );

        $this->finding(
            $inspection,
            [
                'workflow_status' => 'rejected',
            ]
        );

        $this->finding(
            $inspection,
            [
                'workflow_status' =>
                    'resolved_no_action',
            ]
        );

        $valid = $this->finding(
            $inspection
        );

        $rows = $this->service->rows();

        $this->assertCount(1, $rows);

        $this->assertTrue(
            $rows->has(
                'inspection-finding-' . $valid
            )
        );
    }

    public function test_linked_finding_and_observation_are_counted_once(): void
    {
        $observation = $this->observation([
            'status' => 'In progress',
        ]);

        $inspection = $this->inspection();

        $this->finding(
            $inspection,
            [
                'observation_id' => $observation,

                'workflow_status' =>
                    'converted_to_observation',
            ]
        );

        $rows = $this->service->rows();

        $this->assertCount(1, $rows);

        $row = $rows->get(
            'observation-' . $observation
        );

        $this->assertContains(
            'observations',
            $row['source_keys']
        );

        $this->assertContains(
            'inspections',
            $row['source_keys']
        );

        $this->assertSame(
            'in_progress',
            $row['status']
        );
    }

    public function test_foreign_organization_records_are_excluded(): void
    {
        $this->observation([
            'user_id' => 2,
        ]);

        $foreignInspection =
            $this->inspection([
                'user_id' => 2,
            ]);

        $this->finding(
            $foreignInspection
        );

        $this->task([
            'user_id' => 2,
            'created_by_user_id' => 2,
            'is_shared_with_organization' => true,
        ]);

        $this->assertCount(
            0,
            $this->service->rows()
        );
    }

    public function test_private_task_is_visible_only_to_its_creator(): void
    {
        $private = $this->task([
            'created_by_user_id' => 3,
            'is_shared_with_organization' => false,
        ]);

        $shared = $this->task([
            'created_by_user_id' => 3,
            'is_shared_with_organization' => true,
        ]);

        $ownerRows =
            $this->service->rows();

        $this->assertFalse(
            $ownerRows->has(
                'work-task-' . $private
            )
        );

        $this->assertTrue(
            $ownerRows->has(
                'work-task-' . $shared
            )
        );

        Auth::setUser(
            User::query()->findOrFail(3)
        );

        $subuserRows =
            $this->service->rows();

        $this->assertTrue(
            $subuserRows->has(
                'work-task-' . $private
            )
        );

        $this->assertTrue(
            $subuserRows->has(
                'work-task-' . $shared
            )
        );
    }

    public function test_disabled_modules_are_not_included(): void
    {
        $this->observation();

        $this->finding(
            $this->inspection()
        );

        $task = $this->task();

        DB::table('users')
            ->where('id', 1)
            ->update([
                'quick_actions' =>
                    json_encode([
                        'work_tasks',
                    ]),
            ]);

        Auth::setUser(
            User::query()->findOrFail(1)
        );

        $rows = $this->service->rows();

        $this->assertCount(1, $rows);

        $this->assertTrue(
            $rows->has(
                'work-task-' . $task
            )
        );
    }

    public function test_subuser_without_observation_permission_cannot_see_linked_observation(): void
    {
        $observation =
            $this->observation();

        $inspection =
            $this->inspection();

        $finding =
            $this->finding(
                $inspection,
                [
                    'observation_id' => $observation,

                    'workflow_status' =>
                        'converted_to_observation',
                ]
            );

        DB::table('users')
            ->where('id', 3)
            ->update([
                'module_permissions' =>
                    json_encode([
                        'inspections' => ['view'],
                    ]),
            ]);

        Auth::setUser(
            User::query()->findOrFail(3)
        );

        $rows =
            $this->service->rows();

        $this->assertFalse(
            $rows->has(
                'observation-' . $observation
            )
        );

        $this->assertSame(
            'transferred',
            $rows->get(
                'inspection-finding-' . $finding
            )['status']
        );
    }

    public function test_archived_inspection_findings_are_excluded(): void
    {
        $inspection = $this->inspection([
            'deleted_at' => now(),
        ]);

        $this->finding($inspection);

        $this->assertCount(
            0,
            $this->service->rows()
        );
    }

    public function test_deadline_colors_follow_thirty_day_rule(): void
    {
        $this->assertSame(
            'overdue',
            $this->service->deadlineStatus(
                '2026-12-21',
                'open'
            )
        );

        $this->assertSame(
            'due_soon',
            $this->service->deadlineStatus(
                '2026-12-22',
                'open'
            )
        );

        $this->assertSame(
            'due_soon',
            $this->service->deadlineStatus(
                '2027-01-21',
                'open'
            )
        );

        $this->assertSame(
            'valid',
            $this->service->deadlineStatus(
                '2027-01-22',
                'open'
            )
        );

        $this->assertSame(
            'no_date',
            $this->service->deadlineStatus(
                null,
                'open'
            )
        );

        $this->assertSame(
            'closed',
            $this->service->deadlineStatus(
                '2026-12-01',
                'closed'
            )
        );

        $this->assertSame(
            'transferred',
            $this->service->deadlineStatus(
                '2026-12-01',
                'transferred'
            )
        );
    }

    public function test_closed_records_are_not_counted_as_overdue(): void
    {
        $this->observation([
            'status' => 'Complete',

            'completed_at' => now(),

            'target_date' => '2026-12-01',
        ]);

        $this->task([
            'is_done' => true,

            'completed_at' => now(),

            'due_date' => '2026-12-01',
        ]);

        $summary = $this->service->summary(
            $this->service->rows()
        );

        $this->assertSame(
            0,
            $summary['open']
        );

        $this->assertSame(
            0,
            $summary['overdue']
        );

        $this->assertSame(
            2,
            $summary['closed']
        );
    }

    public function test_action_plan_does_not_modify_source_data(): void
    {
        $this->observation();

        $this->finding(
            $this->inspection()
        );

        $this->task();

        $before = [
            'observations' =>
                DB::table('observations')->get()->toArray(),

            'inspection_findings' =>
                DB::table('inspection_findings')->get()->toArray(),

            'work_tasks' =>
                DB::table('work_tasks')->get()->toArray(),
        ];

        $this->service->rows();
        $this->service->rows();

        $after = [
            'observations' =>
                DB::table('observations')->get()->toArray(),

            'inspection_findings' =>
                DB::table('inspection_findings')->get()->toArray(),

            'work_tasks' =>
                DB::table('work_tasks')->get()->toArray(),
        ];

        $this->assertEquals(
            $before,
            $after
        );
    }

    public function test_user_without_source_module_access_cannot_open_action_plan(): void
    {
        DB::table('users')
            ->where('id', 1)
            ->update([
                'quick_actions' =>
                    json_encode([]),
            ]);

        Auth::setUser(
            User::query()->findOrFail(1)
        );

        $this->assertFalse(
            ActionPlan::canAccess()
        );

        $this->assertFalse(
            $this->service->canAccess()
        );
    }

    public function test_navigation_badge_counts_only_open_visible_activities(): void
    {
        $this->observation();

        $this->task();

        $this->task([
            'is_done' => true,
            'completed_at' => now(),
        ]);

        $this->task([
            'user_id' => 2,
            'created_by_user_id' => 2,
        ]);

        $this->task([
            'created_by_user_id' => 3,
            'is_shared_with_organization' => false,
        ]);

        $this->assertSame(
            '2',
            ActionPlan::getNavigationBadge()
        );
    }

    public function test_summary_cards_apply_expected_filters(): void
    {
        $this->observation();

        $this->task();

        \Livewire\Livewire::test(
            ActionPlan::class
        )
            ->call(
                'applySummaryFilter',
                'overdue'
            )
            ->assertSet(
                'tableFilters.status.value',
                'active'
            )
            ->assertSet(
                'tableFilters.deadline.value',
                'overdue'
            )
            ->call(
                'applySummaryFilter',
                'due_soon'
            )
            ->assertSet(
                'tableFilters.deadline.value',
                'due_soon'
            )
            ->call(
                'applySummaryFilter',
                'closed'
            )
            ->assertSet(
                'tableFilters.status.value',
                'closed'
            )
            ->assertSet(
                'tableFilters.deadline.value',
                null
            )
            ->call(
                'applySummaryFilter',
                'open'
            )
            ->assertSet(
                'tableFilters.status.value',
                'active'
            )
            ->assertSet(
                'tableFilters.deadline.value',
                null
            );
    }

    public function test_summary_cards_preserve_filter_lock(): void
    {
        \Livewire\Livewire::test(
            ActionPlan::class
        )
            ->set(
                'tableDeferredFilters.zakljucaj_filtre.isActive',
                true
            )
            ->call(
                'applyTableFilters'
            )
            ->call(
                'applySummaryFilter',
                'overdue'
            )
            ->assertSet(
                'tableFilters.zakljucaj_filtre.isActive',
                true
            )
            ->assertSet(
                'tableFilters.deadline.value',
                'overdue'
            );
    }

    public function test_excel_export_respects_active_filters_and_tenant_scope(): void
    {
        \Maatwebsite\Excel\Facades\Excel::fake();

        $this->observation([
            'action' =>
                'Aktivnost kojoj je istekao rok',

            'target_date' =>
                '2026-12-20',
        ]);

        $this->observation([
            'action' =>
                'Aktivnost s važećim rokom',

            'target_date' =>
                '2027-03-01',
        ]);

        $this->observation([
            'user_id' => 2,

            'action' =>
                'Aktivnost druge organizacije',

            'target_date' =>
                '2026-12-20',
        ]);

        \Livewire\Livewire::test(
            ActionPlan::class
        )
            ->call(
                'applySummaryFilter',
                'overdue'
            )
            ->callAction(
                'export_excel'
            );

        \Maatwebsite\Excel\Facades\Excel::assertDownloaded(
            'akcijski-plan-'
                . now('Europe/Zagreb')
                    ->format('Y-m-d')
                . '.xlsx',

            function (
                \App\Exports\ActionPlanExport $export
            ): bool {
                $rows = $export->collection();

                return $rows->count() === 1
                    && $rows->first()[3]
                        === 'Aktivnost kojoj je istekao rok';
            }
        );
    }

    public function test_excel_export_treats_formula_like_input_as_text(): void
    {
        $export =
            new \App\Exports\ActionPlanExport(
                collect()
            );

        $spreadsheet =
            new \PhpOffice\PhpSpreadsheet\Spreadsheet();

        $cell =
            $spreadsheet
                ->getActiveSheet()
                ->getCell('A1');

        $value = '=1+1';

        $export->bindValue(
            $cell,
            $value
        );

        $this->assertSame(
            's',
            $cell->getDataType()
        );

        $this->assertSame(
            $value,
            $cell->getValue()
        );

        $spreadsheet->disconnectWorksheets();
    }

    public function test_pdf_export_template_contains_only_provided_rows(): void
    {
        $this->observation([
            'action' =>
                'TEST VLASTITA AKTIVNOST',
        ]);

        $this->observation([
            'user_id' => 2,

            'action' =>
                'TEST TUDA AKTIVNOST',
        ]);

        $rows =
            $this->service->rows();

        $html = view(
            'pdf.action-plan',
            [
                'rows' => $rows,

                'summary' =>
                    $this->service->summary(
                        $rows
                    ),

                'generatedAt' =>
                    '22.12.2026. 12:00',
            ]
        )->render();

        $this->assertStringContainsString(
            'TEST VLASTITA AKTIVNOST',
            $html
        );

        $this->assertStringNotContainsString(
            'TEST TUDA AKTIVNOST',
            $html
        );
    }
}