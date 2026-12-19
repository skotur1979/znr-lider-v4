<?php

namespace Tests\Feature;

use App\Imports\PPELogsImport;
use App\Models\Employee;
use App\Models\PPEEquipment;
use App\Models\PPEItem;
use App\Models\PPELog;
use App\Models\User;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PPELogsExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private User $owner;

    private const OIB = '01234567890';

    private const LOGS =
        'personal_protective_equipment_logs';

    private const ITEMS =
        'personal_protective_equipment_items';

    private const HEADERS = [
        'OIB',
        'Naziv OZO',
        'HRN EN Norma',
        'Veličina',
        'Rok uporabe (mjeseci)',
        'Datum izdavanja',
        'Datum vraćanja',
    ];

    /*
    |--------------------------------------------------------------------------
    | Sigurno testno okruženje
    |--------------------------------------------------------------------------
    */

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database')
                !== ':memory:'
            || filled(
                config('database.connections.sqlite.url')
            )
        ) {
            throw new \RuntimeException(
                'Unsafe test database configuration.'
            );
        }

        if (
            DB::connection()->getDriverName()
                !== 'sqlite'
        ) {
            throw new \RuntimeException(
                'SQLite test database is required.'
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
            throw new \RuntimeException(
                'In-memory SQLite database is required.'
            );
        }

        DB::statement(
            'PRAGMA foreign_keys = ON'
        );

        Storage::fake('local');
        Storage::fake('public');

        session()->start();

        $this->createTables();

        $this->owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->createUser(
            2,
            'org_admin'
        );

        Auth::setUser(
            $this->owner
        );

        $this->service =
            app(ExcelImportService::class);
    }

    /*
    |--------------------------------------------------------------------------
    | Testne tablice
    |--------------------------------------------------------------------------
    */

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
            'employees',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->string('name', 191);
                $table->string('OIB', 191)->nullable();
                $table->string('workplace', 191)->nullable();
                $table->string('organization_unit', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->string('phone', 191)->nullable();
                $table->json('pdf')->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'ppe_equipments',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->string('name', 255);
                $table->string('standard', 255)->nullable();

                $table->unsignedInteger(
                    'duration_months'
                )->nullable();

                $table->boolean(
                    'is_active'
                )->default(true);

                $table->json('attachments')->nullable();
                $table->timestamps();

                $table->unique([
                    'user_id',
                    'name',
                ]);
            }
        );

        Schema::create(
            self::LOGS,
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->string('user_last_name', 191);
                $table->string('user_oib', 191);
                $table->string('workplace', 191)->nullable();
                $table->string('organization_unit', 191)->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            self::ITEMS,
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId(
                    'personal_protective_equipment_log_id'
                )
                    ->constrained(self::LOGS)
                    ->cascadeOnDelete();

                $table->foreignId(
                    'ppe_equipment_id'
                )
                    ->nullable()
                    ->constrained('ppe_equipments')
                    ->nullOnDelete();

                $table->string('equipment_name', 191);
                $table->string('standard', 191)->nullable();
                $table->string('size', 191)->nullable();
                $table->string('duration_months', 191)->nullable();
                $table->date('issue_date')->nullable();
                $table->date('end_date')->nullable();
                $table->date('return_date')->nullable();
                $table->text('receiver_signature')->nullable();
                $table->string('signature', 191)->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Testni korisnici i poslovni zapisi
    |--------------------------------------------------------------------------
    */

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        array $modules = [
            'ppe_logs',
            'employees',
            'machines',
        ]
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
                $modules
            ),
            'module_permissions' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail(
            $id
        );
    }

    private function employee(
        array $overrides = []
    ): Employee {
        $id = DB::table('employees')
            ->insertGetId(
                array_replace([
                    'user_id' => 1,
                    'name' => 'Test Zaposlenik',
                    'OIB' => self::OIB,
                    'workplace' => 'Operater',
                    'organization_unit' => 'Proizvodnja',
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $overrides)
            );

        return Employee::withTrashed()
            ->findOrFail($id);
    }

    private function equipment(
        array $overrides = []
    ): PPEEquipment {
        $id = DB::table('ppe_equipments')
            ->insertGetId(
                array_replace([
                    'user_id' => 1,
                    'name' => 'Zaštitna obuća',
                    'standard' => 'EN ISO 20345',
                    'duration_months' => 12,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $overrides)
            );

        return PPEEquipment::query()
            ->findOrFail($id);
    }

    private function log(
        array $overrides = []
    ): PPELog {
        $id = DB::table(self::LOGS)
            ->insertGetId(
                array_replace([
                    'user_id' => 1,
                    'user_last_name' => 'Test Zaposlenik',
                    'user_oib' => self::OIB,
                    'workplace' => 'Operater',
                    'organization_unit' => 'Proizvodnja',
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $overrides)
            );

        return PPELog::withTrashed()
            ->findOrFail($id);
    }

    private function item(
        PPELog $log,
        array $overrides = []
    ): PPEItem {
        $id = DB::table(self::ITEMS)
            ->insertGetId(
                array_replace([
                    'personal_protective_equipment_log_id' =>
                        $log->id,

                    'ppe_equipment_id' => null,
                    'equipment_name' => 'Zaštitna obuća',
                    'standard' => 'EN ISO 20345',
                    'size' => '42',
                    'duration_months' => 12,
                    'issue_date' => '2026-12-18',
                    'end_date' => '2027-12-18',
                    'return_date' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ], $overrides)
            );

        return PPEItem::withTrashed()
            ->findOrFail($id);
    }

    private function row(
        array $overrides = []
    ): array {
        return array_replace([
            0 => self::OIB,
            1 => 'Zaštitna obuća',
            2 => 'EN ISO 20345',
            3 => '42',
            4 => 12,
            5 => '18.12.2026.',
            6 => null,
        ], $overrides);
    }

    /*
    |--------------------------------------------------------------------------
    | Excel datoteke i potvrda
    |--------------------------------------------------------------------------
    */

    private function workbook(
        array $rows,
        array $headers = self::HEADERS,
        ?string $path = null
    ): string {
        if ($path === null) {
            Storage::disk('local')->makeDirectory(
                'excel-import-tests'
            );

            $path = Storage::disk('local')->path(
                'excel-import-tests/'
                . Str::uuid()
                . '.xlsx'
            );
        }

        $spreadsheet = new Spreadsheet();

        try {
            $sheet =
                $spreadsheet->getActiveSheet();

            $sheet->setCellValue(
                'A1',
                'Testni predložak Upisnika OZO'
            );

            $sheet->setCellValue(
                'A2',
                'Zaglavlje u četvrtom retku'
            );

            foreach (
                array_merge([$headers], $rows)
                as $index => $row
            ) {
                foreach (
                    array_values($row)
                    as $column => $value
                ) {
                    if ($value === null) {
                        continue;
                    }

                    if (is_string($value)) {
                        $sheet->setCellValueExplicit(
                            [
                                $column + 1,
                                $index + 4,
                            ],
                            $value,
                            DataType::TYPE_STRING
                        );
                    } else {
                        $sheet->setCellValue(
                            [
                                $column + 1,
                                $index + 4,
                            ],
                            $value
                        );
                    }
                }
            }

            (new Xlsx($spreadsheet))
                ->save($path);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $path;
    }

    private function confirm(
        string $path,
        string $mode = 'new_only'
    ): array {
        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        return $this->service->confirm(
            'ppe_logs',
            $path,
            $token,
            $mode
        );
    }

    private function snapshot(): array
    {
        $snapshot = [];

        foreach ([
            'employees',
            'ppe_equipments',
            self::LOGS,
            self::ITEMS,
            'activity_logs',
        ] as $table) {
            $snapshot[$table] =
                DB::table($table)
                    ->orderBy('id')
                    ->get()
                    ->map(
                        fn ($row): array =>
                            (array) $row
                    )
                    ->all();
        }

        return $snapshot;
    }

    private function assertRejected(
        callable $callback
    ): void {
        try {
            $callback();

            $this->fail(
                'Expected import rejection.'
            );
        } catch (DomainException $e) {
            $this->assertNotSame(
                '',
                $e->getMessage()
            );
        }
    }

    private function assertForbidden(
        callable $callback
    ): void {
        try {
            $callback();

            $this->fail(
                'Expected forbidden operation.'
            );
        } catch (HttpExceptionInterface $e) {
            $this->assertSame(
                403,
                $e->getStatusCode()
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Pregled i osnovni uvoz
    |--------------------------------------------------------------------------
    */

    public function test_preview_does_not_create_logs_items_or_activity_logs(): void
    {
        $this->employee();
        $this->equipment();

        $path = $this->workbook([
            $this->row(),
        ]);

        $before = $this->snapshot();

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertSame(
            $before,
            $this->snapshot()
        );
    }

    public function test_multiple_items_create_only_one_log_for_employee(): void
    {
        $this->employee();

        $equipment = $this->equipment();

        $path = $this->workbook([
            $this->row(),
            $this->row([
                1 => 'Zaštitne rukavice',
                2 => 'EN 388',
                3 => '10',
            ]),
            $this->row([
                1 => 'Zaštitna kaciga',
                2 => 'EN 397',
                3 => null,
            ]),
        ]);

        $counts = $this->confirm($path);

        $this->assertSame(
            3,
            $counts['created']
        );

        $this->assertSame(
            1,
            $counts['logs_created']
        );

        $this->assertSame(
            2,
            $counts['manual_equipment']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            1
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            3
        );

        $log = PPELog::query()->firstOrFail();

        $this->assertSame(
            1,
            (int) $log->user_id
        );

        $this->assertSame(
            self::OIB,
            $log->user_oib
        );

        $this->assertDatabaseHas(
            self::ITEMS,
            [
                'personal_protective_equipment_log_id' =>
                    $log->id,
                'ppe_equipment_id' =>
                    $equipment->id,
                'equipment_name' =>
                    'Zaštitna obuća',
            ]
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_repeated_import_does_not_duplicate_logs_or_items(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $counts = $this->confirm($path);

        $this->assertSame(
            0,
            $counts['created']
        );

        $this->assertSame(
            1,
            $counts['unchanged']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            1
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    public function test_registry_defaults_are_used_for_new_items(): void
    {
        $this->employee();

        $equipment = $this->equipment([
            'duration_months' => 24,
        ]);

        $this->confirm(
            $this->workbook([
                $this->row([
                    2 => null,
                    4 => null,
                ]),
            ])
        );

        $item = PPEItem::query()->firstOrFail();

        $this->assertSame(
            (int) $equipment->id,
            (int) $item->ppe_equipment_id
        );

        $this->assertSame(
            'EN ISO 20345',
            $item->standard
        );

        $this->assertSame(
            24,
            $item->duration_months
        );

        $this->assertSame(
            '2028-12-18',
            $item->end_date->toDateString()
        );
    }

    public function test_zero_duration_uses_registry_duration(): void
    {
        $this->employee();

        $this->equipment([
            'duration_months' => 24,
        ]);

        $this->confirm(
            $this->workbook([
                $this->row([
                    4 => 0,
                ]),
            ])
        );

        $this->assertSame(
            24,
            PPEItem::query()
                ->firstOrFail()
                ->duration_months
        );
    }

    public function test_manual_equipment_does_not_create_registry_record(): void
    {
        $this->employee();

        $counts = $this->confirm(
            $this->workbook([
                $this->row([
                    4 => null,
                ]),
            ])
        );

        $item = PPEItem::query()->firstOrFail();

        $this->assertSame(
            1,
            $counts['manual_equipment']
        );

        $this->assertNull(
            $item->ppe_equipment_id
        );

        $this->assertNull(
            $item->duration_months
        );

        $this->assertNull(
            $item->end_date
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Duplikati i identitet zaduženja
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_rows_are_reported_with_excel_row_number(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
            $this->row(),
        ]);

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertSame(
            1,
            $result->summary()['duplicates']
        );

        $duplicate =
            collect($result->rows())
                ->firstWhere(
                    'status',
                    'duplicate'
                );

        $this->assertSame(
            6,
            $duplicate['row']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );
    }

    public function test_different_sizes_and_issue_dates_are_distinct_items(): void
    {
        $this->employee();

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
                $this->row([
                    3 => '43',
                ]),
                $this->row([
                    5 => '19.12.2026.',
                ]),
            ])
        );

        $this->assertSame(
            3,
            $counts['created']
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            3
        );
    }

    public function test_invalid_row_does_not_reserve_identity_of_valid_row(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row([
                4 => -1,
            ]),
            $this->row(),
        ]);

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertSame(
            0,
            $result->summary()['duplicates']
        );
    }

    public function test_ambiguous_existing_items_are_rejected(): void
    {
        $this->employee();

        $log = $this->log();

        $this->item($log);
        $this->item($log);

        $result = $this->service->preview(
            'ppe_logs',
            $this->workbook([
                $this->row(),
            ])
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertSame(
            0,
            $result->summary()['updated']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Zaposlenici i arhivirani zapisi
    |--------------------------------------------------------------------------
    */

    public function test_missing_employee_is_reported_without_creating_log(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertSame(
            5,
            $result->rows()[0]['row']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );
    }

    public function test_ambiguous_employee_oib_is_rejected(): void
    {
        $this->employee();
        $this->employee([
            'name' => 'Drugi zaposlenik',
        ]);

        $result = $this->service->preview(
            'ppe_logs',
            $this->workbook([
                $this->row(),
            ])
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );
    }

    public function test_archived_employee_cannot_receive_imported_items(): void
    {
        $this->employee([
            'deleted_at' => now(),
        ]);

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ])
        );

        $this->assertSame(
            0,
            $counts['created']
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );
    }

    public function test_archived_log_is_not_restored_or_duplicated(): void
    {
        $this->employee();

        $log = $this->log([
            'deleted_at' => now(),
        ]);

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ]),
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertTrue(
            $log->fresh()->trashed()
        );

        $this->assertDatabaseCount(
            self::LOGS,
            1
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            0
        );
    }

    public function test_ambiguous_existing_logs_are_rejected(): void
    {
        $this->employee();

        $this->log();
        $this->log();

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ])
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            2
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            0
        );
    }

    public function test_archived_item_is_not_updated_restored_or_duplicated(): void
    {
        $this->employee();

        $item = $this->item(
            $this->log(),
            [
                'deleted_at' => now(),
            ]
        );

        $counts = $this->confirm(
            $this->workbook([
                $this->row([
                    4 => 24,
                ]),
            ]),
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertTrue(
            $item->fresh()->trashed()
        );

        $this->assertSame(
            12,
            $item->fresh()->duration_months
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ažuriranje i očuvanje podataka
    |--------------------------------------------------------------------------
    */

    public function test_new_only_does_not_update_existing_item(): void
    {
        $this->employee();

        $item = $this->item(
            $this->log()
        );

        $counts = $this->confirm(
            $this->workbook([
                $this->row([
                    4 => 24,
                ]),
            ])
        );

        $this->assertSame(
            0,
            $counts['updated']
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertSame(
            12,
            $item->fresh()->duration_months
        );
    }

    public function test_update_preserves_item_identity_and_recalculates_expiry(): void
    {
        $this->employee();

        $log = $this->log();

        $item = $this->item($log);

        $counts = $this->confirm(
            $this->workbook([
                $this->row([
                    4 => 24,
                ]),
            ]),
            'new_and_update'
        );

        $item->refresh();

        $this->assertSame(
            1,
            $counts['updated']
        );

        $this->assertSame(
            24,
            $item->duration_months
        );

        $this->assertSame(
            '2028-12-18',
            $item->end_date->toDateString()
        );

        $this->assertSame(
            (int) $log->id,
            (int) $item->personal_protective_equipment_log_id
        );

        $this->assertSame(
            '42',
            $item->size
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    public function test_blank_optional_cells_preserve_existing_data_and_signatures(): void
    {
        $this->employee();

        $signaturePath =
            'ozo-signatures/test-import-signature.png';

        Storage::disk('public')->put(
            $signaturePath,
            'test signature'
        );

        $item = $this->item(
            $this->log(),
            [
                'signature' => $signaturePath,
                'receiver_signature' =>
                    'legacy-signature-data',
                'return_date' => '2026-12-19',
                'end_date' => null,
            ]
        );

        $this->confirm(
            $this->workbook([
                $this->row([
                    2 => null,
                    4 => 24,
                    6 => null,
                ]),
            ]),
            'new_and_update'
        );

        $item->refresh();

        $this->assertSame(
            'EN ISO 20345',
            $item->standard
        );

        $this->assertSame(
            24,
            $item->duration_months
        );

        $this->assertSame(
            '2026-12-19',
            $item->return_date->toDateString()
        );

        $this->assertNull(
            $item->end_date
        );

        $this->assertSame(
            $signaturePath,
            $item->signature
        );

        $this->assertSame(
            'legacy-signature-data',
            $item->getRawOriginal(
                'receiver_signature'
            )
        );

        Storage::disk('public')->assertExists(
            $signaturePath
        );
    }

    public function test_return_date_clears_end_date(): void
    {
        $this->employee();

        $item = $this->item(
            $this->log()
        );

        $this->confirm(
            $this->workbook([
                $this->row([
                    6 => '19.12.2026.',
                ]),
            ]),
            'new_and_update'
        );

        $item->refresh();

        $this->assertSame(
            '2026-12-19',
            $item->return_date->toDateString()
        );

        $this->assertNull(
            $item->end_date
        );
    }

    public function test_existing_manual_item_can_be_linked_to_registry(): void
    {
        $this->employee();

        $item = $this->item(
            $this->log()
        );

        $equipment = $this->equipment();

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ]),
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['updated']
        );

        $this->assertSame(
            (int) $equipment->id,
            (int) $item->fresh()->ppe_equipment_id
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    public function test_inactive_registry_item_preserves_existing_relation(): void
    {
        $this->employee();

        $equipment = $this->equipment([
            'is_active' => false,
        ]);

        $item = $this->item(
            $this->log(),
            [
                'ppe_equipment_id' =>
                    $equipment->id,
            ]
        );

        $this->confirm(
            $this->workbook([
                $this->row([
                    4 => 24,
                ]),
            ]),
            'new_and_update'
        );

        $this->assertSame(
            (int) $equipment->id,
            (int) $item->fresh()->ppe_equipment_id
        );

        $this->assertFalse(
            $equipment->fresh()->is_active
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    public function test_employee_snapshot_is_updated_only_in_update_mode(): void
    {
        $this->employee([
            'workplace' => 'Novi poslovi',
        ]);

        $log = $this->log();

        $this->item($log);

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->confirm($path);

        $this->assertSame(
            'Operater',
            $log->fresh()->workplace
        );

        $counts = $this->confirm(
            $path,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['updated']
        );

        $this->assertSame(
            1,
            $counts['logs_updated']
        );

        $this->assertSame(
            'Novi poslovi',
            $log->fresh()->workplace
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validacija Excel datoteke
    |--------------------------------------------------------------------------
    */

    public function test_missing_required_header_blocks_confirmation(): void
    {
        $path = $this->workbook(
            [],
            [
                'OIB',
                'Naziv OZO',
            ]
        );

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['file_errors']
        );

        $this->assertRejected(
            fn () => $this->confirm($path)
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );
    }

    public function test_duplicate_header_alias_blocks_confirmation(): void
    {
        $headers = self::HEADERS;

        $headers[] = 'OZO';

        $path = $this->workbook(
            [],
            $headers
        );

        $result = $this->service->preview(
            'ppe_logs',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['file_errors']
        );

        $this->assertRejected(
            fn () => $this->confirm($path)
        );
    }

    public function test_legacy_header_aliases_are_supported(): void
    {
        $this->employee();

        $path = $this->workbook(
            [
                $this->row(),
            ],
            [
                'OIB',
                'OZO',
                'Norma',
                'Veličina',
                'Rok mjeseci',
                'Izdano',
                'Vraćeno',
            ]
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );
    }

    public function test_missing_required_fields_have_correct_row_numbers(): void
    {
        $this->employee();

        $result = $this->service->preview(
            'ppe_logs',
            $this->workbook([
                $this->row([
                    0 => null,
                ]),
                $this->row([
                    1 => null,
                ]),
                $this->row([
                    5 => null,
                ]),
            ])
        );

        $this->assertSame(
            3,
            $result->summary()['errors']
        );

        $this->assertSame(
            [5, 6, 7],
            collect($result->rows())
                ->pluck('row')
                ->all()
        );
    }

    public function test_invalid_dates_and_reversed_return_dates_are_rejected(): void
    {
        $this->employee();

        $result = $this->service->preview(
            'ppe_logs',
            $this->workbook([
                $this->row([
                    5 => '31.02.2027.',
                ]),
                $this->row([
                    5 => 'neispravan datum',
                ]),
                $this->row([
                    6 => '17.12.2026.',
                ]),
                $this->row([
                    6 => '31.02.2027.',
                ]),
            ])
        );

        $this->assertSame(
            4,
            $result->summary()['errors']
        );

        $this->assertSame(
            0,
            $result->summary()['created']
        );
    }

    public function test_numeric_excel_date_and_two_digit_year_are_preserved(): void
    {
        $this->employee();

        $serial = ExcelDate::PHPToExcel(
            Carbon::create(
                2028,
                2,
                29
            )->startOfDay()
        );

        $counts = $this->confirm(
            $this->workbook([
                $this->row([
                    5 => $serial,
                ]),
                $this->row([
                    5 => '18.12.26.',
                ]),
            ])
        );

        $this->assertSame(
            2,
            $counts['created']
        );

        $this->assertSame(
            1,
            PPEItem::query()
                ->whereDate(
                    'issue_date',
                    '2028-02-29'
                )
                ->count()
        );

        $this->assertSame(
            1,
            PPEItem::query()
                ->whereDate(
                    'issue_date',
                    '2026-12-18'
                )
                ->count()
        );
    }

    public function test_invalid_duration_and_length_limits_are_rejected(): void
    {
        $this->employee();

        $result = $this->service->preview(
            'ppe_logs',
            $this->workbook([
                $this->row([
                    4 => 'tekst',
                ]),
                $this->row([
                    4 => -1,
                ]),
                $this->row([
                    4 => 121,
                ]),
                $this->row([
                    4 => 12.5,
                ]),
                $this->row([
                    1 => str_repeat('A', 192),
                ]),
                $this->row([
                    2 => str_repeat('A', 192),
                ]),
                $this->row([
                    3 => str_repeat('A', 21),
                ]),
            ])
        );

        $this->assertSame(
            7,
            $result->summary()['errors']
        );

        $this->assertSame(
            0,
            $result->summary()['created']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant izolacija i ovlasti
    |--------------------------------------------------------------------------
    */

    public function test_employee_from_other_organization_is_not_matched(): void
    {
        $this->employee([
            'user_id' => 2,
        ]);

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ])
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );
    }

    public function test_other_organization_log_and_registry_are_not_reused(): void
    {
        $this->employee();

        $this->employee([
            'user_id' => 2,
        ]);

        $foreignEquipment = $this->equipment([
            'user_id' => 2,
        ]);

        $foreignLog = $this->log([
            'user_id' => 2,
        ]);

        $foreignItem = $this->item(
            $foreignLog,
            [
                'ppe_equipment_id' =>
                    $foreignEquipment->id,
            ]
        );

        $original =
            $foreignItem->getRawOriginal();

        $counts = $this->confirm(
            $this->workbook([
                $this->row(),
            ]),
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['created']
        );

        $ownLog = PPELog::query()
            ->where('user_id', 1)
            ->firstOrFail();

        $this->assertNull(
            $ownLog->items()
                ->firstOrFail()
                ->ppe_equipment_id
        );

        $this->assertSame(
            $original,
            $foreignItem->fresh()->getRawOriginal()
        );
    }

    public function test_subuser_import_belongs_to_owner_and_logs_actor(): void
    {
        $this->employee();

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1
            )
        );

        $this->assertSame(
            1,
            $this->confirm(
                $this->workbook([
                    $this->row(),
                ])
            )['created']
        );

        $this->assertDatabaseHas(
            self::LOGS,
            [
                'user_id' => 1,
                'user_oib' => self::OIB,
            ]
        );

        $this->assertDatabaseMissing(
            self::LOGS,
            [
                'user_id' => 3,
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'user_id' => 3,
                'owner_id' => 1,
                'module' => 'Upisnik OZO',
                'action' => 'import',
            ]
        );
    }

    public function test_disabled_ppe_module_blocks_import(): void
    {
        DB::table('users')
            ->where('id', 1)
            ->update([
                'quick_actions' =>
                    json_encode([
                        'employees',
                        'machines',
                    ]),
            ]);

        Auth::setUser(
            $this->owner->fresh()
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertForbidden(
            fn () => $this->service->prepare(
                'ppe_logs',
                $path
            )
        );
    }

    public function test_superadmin_cannot_import_ppe_logs(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'super_admin'
            )
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertForbidden(
            fn () => $this->service->prepare(
                'ppe_logs',
                $path
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera valjanosti pregleda
    |--------------------------------------------------------------------------
    */

    public function test_changed_employee_invalidates_preview(): void
    {
        $employee = $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        DB::table('employees')
            ->where('id', $employee->id)
            ->update([
                'workplace' => 'Promijenjeno',
            ]);

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );
    }

    public function test_changed_registry_invalidates_preview(): void
    {
        $this->employee();

        $equipment = $this->equipment();

        $path = $this->workbook([
            $this->row([
                4 => null,
            ]),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        DB::table('ppe_equipments')
            ->where('id', $equipment->id)
            ->update([
                'duration_months' => 24,
            ]);

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            0
        );
    }

    public function test_changed_item_invalidates_preview(): void
    {
        $this->employee();

        $item = $this->item(
            $this->log()
        );

        $path = $this->workbook([
            $this->row([
                4 => 24,
            ]),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        DB::table(self::ITEMS)
            ->where('id', $item->id)
            ->update([
                'standard' =>
                    'Ručna promjena norme',
            ]);

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            12,
            $item->fresh()->duration_months
        );
    }

    public function test_log_created_after_preview_invalidates_confirmation(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        $this->log();

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertDatabaseCount(
            self::LOGS,
            1
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            0
        );
    }

    public function test_changed_excel_file_invalidates_preview(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        $this->workbook(
            [
                $this->row([
                    4 => 24,
                ]),
            ],
            self::HEADERS,
            $path
        );

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );
    }

    public function test_preview_token_cannot_be_used_by_another_user(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1
            )
        );

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );
    }

    public function test_revoked_module_access_blocks_confirmation(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        DB::table('users')
            ->where('id', 1)
            ->update([
                'quick_actions' =>
                    json_encode([
                        'employees',
                    ]),
            ]);

        Auth::setUser(
            $this->owner->fresh()
        );

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        $this->travel(16)->minutes();

        try {
            $this->assertRejected(
                fn () => $this->service->confirm(
                    'ppe_logs',
                    $path,
                    $token,
                    'new_only'
                )
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_confirmed_token_is_consumed_and_import_logged_once(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        $this->service->confirm(
            'ppe_logs',
            $path,
            $token,
            'new_only'
        );

        $this->assertRejected(
            fn () => $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertSame(
            1,
            DB::table('activity_logs')
                ->where(
                    'module',
                    'Upisnik OZO'
                )
                ->where(
                    'action',
                    'import'
                )
                ->count()
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Transakcija i kompatibilnost
    |--------------------------------------------------------------------------
    */

    public function test_failed_insert_rolls_back_logs_items_and_activity_logs(): void
    {
        $this->employee();

        $path = $this->workbook([
            $this->row(),
            $this->row([
                1 => 'TEST BLOCKED',
            ]),
        ]);

        $token = $this->service->prepare(
            'ppe_logs',
            $path
        );

        $before = $this->snapshot();

        DB::unprepared(
            "
            CREATE TRIGGER reject_ppe_item_insert
            BEFORE INSERT ON personal_protective_equipment_items
            WHEN NEW.equipment_name = 'TEST BLOCKED'
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Forced PPE item insert failure'
                );
            END;
            "
        );

        try {
            $this->service->confirm(
                'ppe_logs',
                $path,
                $token,
                'new_only'
            );

            $this->fail(
                'Expected database insert failure.'
            );
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Forced PPE item insert failure',
                $e->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER IF EXISTS reject_ppe_item_insert'
            );
        }

        $this->assertSame(
            $before,
            $this->snapshot()
        );

        $this->assertDatabaseCount(
            self::LOGS,
            0
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            0
        );
    }

    public function test_original_direct_import_remains_compatible(): void
    {
        $this->employee();
        $this->equipment();

        $path = $this->workbook([
            $this->row(),
        ]);

        $import = new PPELogsImport(
            1
        );

        Excel::import(
            $import,
            $path
        );

        $this->assertSame(
            1,
            $import->created
        );

        $this->assertDatabaseCount(
            self::LOGS,
            1
        );

        $this->assertDatabaseCount(
            self::ITEMS,
            1
        );
    }
}