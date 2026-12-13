<?php

namespace Tests\Feature;

use App\Exports\WorkLocationReportExport;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\WorkLocationActivitySummaryService;
use App\Services\WorkLocationReportService;
use App\Services\WorkLocationStatisticsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class WorkLocationReportIntegrityTest extends TestCase
{
    protected User $owner;
    protected User $foreignOwner;
    protected WorkLocation $location;
    protected WorkLocation $otherLocation;
    protected WorkLocationReportService $reports;

    protected const OBSERVATIONS = "Zapa\u{017E}anja";
    protected const INSPECTIONS = 'Nadzori i 5S';
    protected const PERMITS = 'Dozvole za rad';
    protected const INCIDENTS = "Incidenti \u{2013} ozljede";
    protected const SUMMARY = 'Sigurnost i aktivnosti';
    protected const HISTORY = 'Povijest dodjela';

    protected const ACTIVITY_TITLES = [
        'observations' => self::OBSERVATIONS,
        'inspections' => self::INSPECTIONS,
        'workPermits' => self::PERMITS,
        'incidents' => self::INCIDENTS,
    ];

    protected const MODULES = [
        'work_locations',
        'observations',
        'inspections',
        'work_permits',
        'incidents',
    ];

    protected function setUp(): void
    {
        parent::setUp();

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
        $this->runLocationMigrations();

        $this->owner = $this->createUser(1, 'org_admin');

        $this->foreignOwner = $this->createUser(
            2,
            'org_admin'
        );

        $this->location = $this->createLocation(
            'Report test location',
            1
        );

        $this->otherLocation = $this->createLocation(
            'Another work location',
            1
        );

        $this->actingAs($this->owner);

        $this->reports = app(
            WorkLocationReportService::class
        );

        $this->seedActivityRecords();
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
            $table->text('pdf')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('observations', function (Blueprint $table): void {

            $this->activityColumns($table);

            $table->string('source')->default('internal');
            $table->unsignedBigInteger('source_qr_code_id')->nullable();
            $table->date('incident_date')->nullable();
            $table->string('observation_type');
            $table->string('priority')->nullable();
            $table->string('location')->nullable();
            $table->text('item')->nullable();
            $table->string('responsible')->nullable();
            $table->unsignedBigInteger('responsible_user_id')->nullable();
            $table->date('target_date')->nullable();
            $table->string('status');
        });

        Schema::create('inspections', function (Blueprint $table): void {

            $this->activityColumns($table);

            $table->string('number')->nullable();
            $table->string('inspection_type')->default('general');
            $table->string('title');
            $table->string('location')->nullable();
            $table->date('performed_at')->nullable();
            $table->string('status')->nullable();
            $table->string('overall_status')->nullable();
            $table->integer('five_s_score')->nullable();
        });

        Schema::create('inspection_findings', function (Blueprint $table): void {

            $table->id();

            $table->foreignId('inspection_id')
                ->constrained('inspections')
                ->cascadeOnDelete();

            $table->string('title')->nullable();
            $table->timestamps();
        });

        Schema::create('inspection_zones', function (Blueprint $table): void {

            $table->id();

            $table->foreignId('inspection_id')
                ->constrained('inspections')
                ->cascadeOnDelete();

            $table->string('name');
            $table->integer('sort_order')->default(0);
            $table->decimal('total_points', 10, 2)->default(0);
            $table->decimal('max_points', 10, 2)->default(0);
            $table->decimal('percentage', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('inspection_questions', function (Blueprint $table): void {

            $table->id();

            $table->foreignId('inspection_zone_id')
                ->constrained('inspection_zones')
                ->cascadeOnDelete();

            $table->string('section')->nullable();
            $table->text('question');
            $table->timestamps();
        });

        Schema::create('inspection_answers', function (Blueprint $table): void {

            $table->id();

            $table->foreignId('inspection_zone_id')
                ->constrained('inspection_zones')
                ->cascadeOnDelete();

            $table->foreignId('inspection_question_id')
                ->constrained('inspection_questions')
                ->cascadeOnDelete();

            $table->integer('score')->default(0);
            $table->timestamps();
        });

        Schema::create('work_permits', function (Blueprint $table): void {

            $this->activityColumns($table);

            $table->string('permit_number');
            $table->date('issue_date');
            $table->text('work_description')->nullable();
            $table->dateTime('valid_from')->nullable();
            $table->dateTime('valid_until')->nullable();
            $table->dateTime('extension_valid_from')->nullable();
            $table->dateTime('extension_valid_until')->nullable();
            $table->boolean('works_finished')->nullable();

            $table->unique(['user_id', 'permit_number']);
        });

        Schema::create('incidents', function (Blueprint $table): void {

            $this->activityColumns($table);

            $table->string('location');
            $table->string('type_of_incident');
            $table->date('date_occurred')->nullable();
            $table->date('date_of_return')->nullable();
            $table->integer('working_days_lost')->nullable();
            $table->boolean('active')->default(true);
        });
    }

    protected function activityColumns(Blueprint $table): void
    {
        $table->id();

        $table->foreignId('user_id')
            ->constrained('users')
            ->cascadeOnDelete();

        $table->timestamps();
        $table->softDeletes();
    }

    protected function runLocationMigrations(): void
    {
        $migrations = [
            '2026_12_08_170000_create_work_locations_table.php',
            '2026_12_10_190000_add_work_location_id_to_observations_table.php',
            '2026_12_12_113000_add_work_location_id_to_inspections_table.php',
            '2026_12_12_160000_add_work_location_id_to_work_permits_table.php',
            '2026_12_12_193000_add_work_location_id_to_incidents_table.php',
        ];

        foreach ($migrations as $migration) {
            (require database_path(
                'migrations/' . $migration
            ))->up();
        }

        $this->assertSame(
            1,
            (int) DB::selectOne(
                'PRAGMA foreign_keys'
            )->foreign_keys
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Test fixtures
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
            'name' => 'Report test user ' . $id,
            'email' => 'report' . $id . '@example.test',
            'organization_name' =>
                'Test organization ' . ($parentId ?? $id),
            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => false,
            'is_active' => true,
            'account_status' => 'active',
            'quick_actions' => json_encode(self::MODULES),
            'module_permissions' => $permissions === null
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

    protected function insertActivity(
        string $table,
        array $data
    ): int {

        return DB::table($table)->insertGetId(
            array_replace([
                'user_id' => $this->owner->id,
                'work_location_id' => $this->location->id,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => null,
            ], $data)
        );
    }

    protected function observationData(
        array $overrides = []
    ): array {

        return array_replace([
            'incident_date' => '2026-12-10',
            'observation_type' => 'Negative Observation',
            'priority' => 'medium',
            'location' => 'Test production area',
            'item' => 'OBS-OWN-CURRENT',
            'responsible' => 'Test responsible person',
            'target_date' => '2026-12-20',
            'status' => 'Not started',
        ], $overrides);
    }

    protected function seedActivityRecords(): void
    {
        $this->insertActivity(
            'observations',
            $this->observationData()
        );

        $this->insertActivity(
            'observations',
            $this->observationData([
                'incident_date' => '2025-12-10',
                'item' => 'OBS-OWN-PREVIOUS',
                'status' => 'Complete',
            ])
        );

        $this->insertActivity(
            'observations',
            $this->observationData([
                'user_id' => $this->foreignOwner->id,
                'item' => 'OBS-FOREIGN-SECRET',
            ])
        );

        $this->insertActivity(
            'observations',
            $this->observationData([
                'work_location_id' => $this->otherLocation->id,
                'item' => 'OBS-OTHER-LOCATION',
            ])
        );

        $this->insertActivity(
            'observations',
            $this->observationData([
                'work_location_id' => null,
                'item' => 'OBS-UNLINKED',
            ])
        );

        $this->insertActivity(
            'observations',
            $this->observationData([
                'deleted_at' => now(),
                'item' => 'OBS-DELETED',
            ])
        );

        $inspectionId = $this->insertActivity(
            'inspections',
            [
                'number' => '001/2026',
                'inspection_type' => 'general',
                'title' => 'INSPECTION-OWN',
                'performed_at' => '2026-12-10',
            ]
        );

        DB::table('inspection_findings')->insert([
            'inspection_id' => $inspectionId,
            'title' => 'Test finding',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $fiveSId = $this->insertActivity(
            'inspections',
            [
                'number' => '002/2026',
                'inspection_type' => 'five_s',
                'title' => 'FIVES-OWN',
                'performed_at' => '2026-12-09',
                'five_s_score' => 80,
            ]
        );

        $zoneId = DB::table('inspection_zones')->insertGetId([
            'inspection_id' => $fiveSId,
            'name' => 'Test zone',
            'total_points' => 4,
            'max_points' => 5,
            'percentage' => 80,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $questionId = DB::table('inspection_questions')->insertGetId([
            'inspection_zone_id' => $zoneId,
            'section' => '5S',
            'question' => 'Test question',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('inspection_answers')->insert([
            'inspection_zone_id' => $zoneId,
            'inspection_question_id' => $questionId,
            'score' => 4,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->insertActivity(
            'work_permits',
            [
                'permit_number' => '005/2026',
                'issue_date' => '2026-12-12',
                'work_description' => 'PERMIT-OWN',
                'valid_from' => '2026-12-12 08:00:00',
                'valid_until' => '2026-12-12 16:00:00',
                'works_finished' => false,
            ]
        );

        $this->insertActivity(
            'incidents',
            [
                'location' => 'INCIDENT-OWN',
                'type_of_incident' => 'LTA',
                'date_occurred' => '2026-12-07',
                'date_of_return' => '2026-12-11',
                'working_days_lost' => 3,
            ]
        );
    }

    protected function section(
        array $report,
        string $title
    ): array {

        $section = collect($report['sections'])
            ->firstWhere('title', $title);

        $this->assertNotNull(
            $section,
            'Missing report section: ' . $title
        );

        return $section;
    }

    protected function titles(array $report): array
    {
        return array_column($report['sections'], 'title');
    }

    protected function summaryLabels(array $report): array
    {
        $summary = collect($report['sections'])
            ->firstWhere('title', self::SUMMARY);

        return array_column($summary['rows'] ?? [], 0);
    }

    protected function assertReportBlocked(): void
    {
        try {
            $this->reports->build($this->location, true);

            $this->fail(
                'Unauthorized report access was allowed.'
            );

        } catch (HttpExceptionInterface $exception) {

            $this->assertContains(
                $exception->getStatusCode(),
                [403, 404]
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Report consistency
    |--------------------------------------------------------------------------
    */

    public function test_owner_report_contains_only_authorized_linked_activity_records(): void
    {
        $report = $this->reports->build($this->location);

        $this->assertSame(
            $this->location->id,
            $report['location_id']
        );

        $summary = $this->section($report, self::SUMMARY);

        $this->assertSame(
            array_values(self::ACTIVITY_TITLES),
            array_column($summary['rows'], 0)
        );

        $this->assertSame(
            [2, 2, 1, 1],
            array_column($summary['rows'], 1)
        );

        $service = app(
            WorkLocationActivitySummaryService::class
        );

        foreach (self::ACTIVITY_TITLES as $method => $title) {

            $normal = $service->{$method}($this->location);

            $detailed = $service->{$method}(
                $this->location,
                true
            );

            $section = $this->section($report, $title);

            $this->assertArrayNotHasKey('rows', $normal);

            $this->assertCount(
                $detailed['total'],
                $detailed['rows']
            );

            $this->assertSame(
                $detailed['rows'],
                $section['rows']
            );

            foreach ($section['rows'] as $row) {
                $this->assertCount(
                    count($section['headings']),
                    $row
                );
            }

            unset($detailed['rows']);

            $this->assertSame($normal, $detailed);
        }

        $observations = $this->section(
            $report,
            self::OBSERVATIONS
        );

        $this->assertSame(
            ['OBS-OWN-CURRENT', 'OBS-OWN-PREVIOUS'],
            array_column($observations['rows'], 3)
        );

        $inspections = $this->section(
            $report,
            self::INSPECTIONS
        );

        $this->assertSame(1, $inspections['rows'][0][4]);
        $this->assertSame('80%', $inspections['rows'][1][5]);

        $permits = $this->section($report, self::PERMITS);

        $this->assertSame(
            "Vremenski va\u{017E}e\u{0107}a",
            $permits['rows'][0][6]
        );

        $incidents = $this->section($report, self::INCIDENTS);

        $this->assertSame(
            ['07.12.2026.', 'LTA', 'INCIDENT-OWN', 3],
            $incidents['rows'][0]
        );
    }

    public function test_history_option_and_original_resource_statistics_are_preserved(): void
    {
        $normal = $this->reports->build($this->location, false);

        $withHistory = $this->reports->build(
            $this->location,
            true
        );

        $this->assertNotContains(
            self::HISTORY,
            $this->titles($normal)
        );

        $this->assertContains(
            self::HISTORY,
            $this->titles($withHistory)
        );

        $this->assertCount(
            count($normal['sections']) + 1,
            $withHistory['sections']
        );

        $statistics = app(
            WorkLocationStatisticsService::class
        )->calculate($this->location, true);

        $this->assertSame(
            $statistics['totals'],
            $normal['totals']
        );

        $this->assertEquals(
            collect($statistics['rows'])->sum('count'),
            $normal['total_resources']
        );

        $this->assertSame(
            $normal['totals'],
            $withHistory['totals']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Report authorization
    |--------------------------------------------------------------------------
    */

    public function test_restricted_modules_are_excluded_from_summary_details_and_exports(): void
    {
        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'work_locations' => ['view'],
                'observations' => [],
                'inspections' => [],
            ]
        );

        $this->actingAs($member);

        $report = $this->reports->build(
            $this->location,
            true
        );

        $titles = $this->titles($report);
        $labels = $this->summaryLabels($report);

        foreach ([self::OBSERVATIONS, self::INSPECTIONS] as $title) {

            $this->assertNotContains($title, $titles);
            $this->assertNotContains($title, $labels);
        }

        foreach ([self::PERMITS, self::INCIDENTS] as $title) {

            $this->assertContains($title, $titles);
            $this->assertContains($title, $labels);
        }

        $workbook = app(
            WorkLocationReportExport::class
        )->workbook($report);

        try {

            $this->assertSame(
                $titles,
                $workbook->getSheetNames()
            );

            $this->assertNull(
                $workbook->getSheetByName(self::OBSERVATIONS)
            );

            $this->assertNull(
                $workbook->getSheetByName(self::INSPECTIONS)
            );

        } finally {

            $workbook->disconnectWorksheets();
        }

        $html = view(
            'pdf.work-location-report',
            $report
        )->render();

        $this->assertStringNotContainsString(
            'OBS-OWN-CURRENT',
            $html
        );

        $this->assertStringNotContainsString(
            'INSPECTION-OWN',
            $html
        );

        $this->assertStringContainsString(
            'INCIDENT-OWN',
            $html
        );
    }

    public function test_activity_summary_is_hidden_when_all_activity_modules_are_disabled(): void
    {
        DB::table('users')
            ->where('id', $this->owner->id)
            ->update([
                'quick_actions' => json_encode(['work_locations']),
            ]);

        $this->actingAs($this->owner->fresh());

        $report = $this->reports->build($this->location);
        $titles = $this->titles($report);

        $this->assertNotContains(self::SUMMARY, $titles);

        foreach (self::ACTIVITY_TITLES as $title) {
            $this->assertNotContains($title, $titles);
        }

        $this->assertContains("Sa\u{017E}etak", $titles);
        $this->assertContains('Pregled rokova', $titles);
    }

    public function test_report_is_denied_without_location_view_permission(): void
    {
        $member = $this->createUser(
            3,
            'org_user',
            $this->owner->id,
            [
                'work_locations' => [],
                'observations' => ['view'],
                'inspections' => ['view'],
            ]
        );

        $this->actingAs($member);
        $this->assertReportBlocked();
    }

    public function test_foreign_organization_cannot_export_location_report(): void
    {
        $this->actingAs($this->foreignOwner);
        $this->assertReportBlocked();
    }

    /*
    |--------------------------------------------------------------------------
    | Excel and PDF output
    |--------------------------------------------------------------------------
    */

    public function test_excel_preserves_dates_numbers_and_formula_like_text_after_serialization(): void
    {
        $formulaValues = [
            '=1+1',
            '+1+1',
            '-1+1',
            '@SUM(1,1)',
        ];

        foreach ($formulaValues as $value) {

            $this->insertActivity(
                'observations',
                $this->observationData(['item' => $value])
            );
        }

        $report = $this->reports->build($this->location);

        $workbook = app(
            WorkLocationReportExport::class
        )->workbook($report);

        $path = tempnam(
            storage_path('framework/testing'),
            'znr-report-'
        );

        $this->assertNotFalse($path);

        $loaded = null;

        try {

            (new Xlsx($workbook))->save($path);

            $loaded = IOFactory::createReader('Xlsx')
                ->load($path);

            $this->assertSame(
                $this->titles($report),
                $loaded->getSheetNames()
            );

            $sheet = $loaded->getSheetByName(
                self::OBSERVATIONS
            );

            $this->assertNotNull($sheet);

            $this->assertSame(
                DataType::TYPE_NUMERIC,
                $sheet->getCell('A2')->getDataType()
            );

            $this->assertTrue(
                Date::isDateTime($sheet->getCell('A2'))
            );

            $found = [];

            for (
                $row = 2;
                $row <= $sheet->getHighestDataRow();
                $row++
            ) {

                $cell = $sheet->getCell('D' . $row);

                if (
                    in_array(
                        $cell->getValue(),
                        $formulaValues,
                        true
                    )
                ) {
                    $this->assertSame(
                        DataType::TYPE_STRING,
                        $cell->getDataType()
                    );

                    $found[] = $cell->getValue();
                }
            }

            $this->assertEqualsCanonicalizing(
                $formulaValues,
                $found
            );

            $permits = $loaded->getSheetByName(self::PERMITS);

            $this->assertSame(
                '005/2026',
                $permits->getCell('A2')->getValue()
            );

            $this->assertSame(
                DataType::TYPE_STRING,
                $permits->getCell('A2')->getDataType()
            );

            $this->assertTrue(
                Date::isDateTime($permits->getCell('C2'))
            );

            $incidents = $loaded->getSheetByName(self::INCIDENTS);

            $this->assertSame(
                DataType::TYPE_NUMERIC,
                $incidents->getCell('D2')->getDataType()
            );

            $this->assertEquals(
                3,
                $incidents->getCell('D2')->getValue()
            );

        } finally {

            $workbook->disconnectWorksheets();

            if ($loaded !== null) {
                $loaded->disconnectWorksheets();
            }

            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_pdf_is_generated_and_user_supplied_html_is_escaped(): void
    {
        $this->insertActivity(
            'observations',
            $this->observationData([
                'item' => '<script>reportTest()</script>',
            ])
        );

        $report = $this->reports->build(
            $this->location,
            true
        );

        $html = view(
            'pdf.work-location-report',
            $report
        )->render();

        $this->assertStringContainsString(
            self::SUMMARY,
            $html
        );

        $this->assertStringContainsString(
            'INCIDENT-OWN',
            $html
        );

        $this->assertStringNotContainsString(
            '<script>reportTest()</script>',
            $html
        );

        $this->assertStringContainsString(
            '&lt;script&gt;reportTest()&lt;/script&gt;',
            $html
        );

        $pdf = Pdf::loadView(
            'pdf.work-location-report',
            $report
        )
            ->setPaper('a4', 'landscape')
            ->setOptions([
                'defaultFont' => 'DejaVu Sans',
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
            ])
            ->output();

        $this->assertStringStartsWith('%PDF-', $pdf);
    }

    /*
    |--------------------------------------------------------------------------
    | Archived locations and empty reports
    |--------------------------------------------------------------------------
    */

    public function test_archived_location_keeps_activity_history_without_modifying_records(): void
    {
        DB::table('work_locations')
            ->where('id', $this->location->id)
            ->update([
                'status' => 'inactive',
                'archived_at' => now(),
            ]);

        $tables = [
            'work_locations',
            'observations',
            'inspections',
            'work_permits',
            'incidents',
        ];

        $snapshot = function () use ($tables): array {

            $data = [];

            foreach ($tables as $table) {

                $data[$table] = DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->map(fn ($row): array => (array) $row)
                    ->all();
            }

            return $data;
        };

        $before = $snapshot();

        $report = $this->reports->build(
            $this->location->fresh(),
            true
        );

        $summary = $this->section($report, self::SUMMARY);

        $this->assertSame(
            [2, 2, 1, 1],
            array_column($summary['rows'], 1)
        );

        $this->assertSame($before, $snapshot());
    }

    public function test_empty_location_has_empty_activity_sections_and_zero_counts(): void
    {
        $emptyLocation = $this->createLocation(
            'Empty report location',
            $this->owner->id
        );

        $report = $this->reports->build($emptyLocation);

        $summary = $this->section($report, self::SUMMARY);

        $this->assertSame(
            [0, 0, 0, 0],
            array_column($summary['rows'], 1)
        );

        foreach (self::ACTIVITY_TITLES as $title) {

            $section = $this->section($report, $title);

            $this->assertSame([], $section['rows']);
        }

        $html = view(
            'pdf.work-location-report',
            $report
        )->render();

        $this->assertStringContainsString(
            'Nema povezanih zapisa.',
            $html
        );
    }
}