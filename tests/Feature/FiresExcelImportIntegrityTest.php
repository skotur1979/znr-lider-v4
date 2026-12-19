<?php

namespace Tests\Feature;

use App\Models\Fire;
use App\Models\Machine;
use App\Models\User;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class FiresExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private const HEADERS = [
        'Mjesto',
        'Tip',
        'Tvornički broj/Godina proizvodnje',
        'Serijski broj evidencijske naljepnice',
        'Datum periodičkog servisa',
        'Vrijedi do',
        'Datum redovnog pregleda',
        'Serviser',
        'Uočljivost',
        'Uočeni nedostaci',
        'Postupci otklanjanja',
    ];

    private const MACHINE_HEADERS = [
        'Naziv',
        'Tvornički broj',
        'Vrijedi od',
        'Vrijedi do',
        'Lokacija',
    ];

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

        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new \RuntimeException(
                'SQLite is required.'
            );
        }

        $database = collect(
            DB::select('PRAGMA database_list')
        )->firstWhere('name', 'main');

        if (! $database || $database->file !== '') {
            throw new \RuntimeException(
                'In-memory SQLite is required.'
            );
        }

        DB::statement('PRAGMA foreign_keys = ON');

        Storage::fake('local');
        Storage::fake('public');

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

        Auth::setUser($owner);

        $this->service = app(
            ExcelImportService::class
        );
    }

    private function createTables(): void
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

        Schema::create('machines', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('name', 255);
            $table->string('manufacturer', 255)->nullable();
            $table->string('factory_number', 125)->nullable();
            $table->string('inventory_number', 125)->nullable();
            $table->date('examination_valid_from');
            $table->date('examination_valid_until');
            $table->string('location', 255);
            $table->string('remark', 1024)->nullable();
            $table->json('pdf')->nullable();
            $table->string('examined_by', 191)->nullable();
            $table->string('report_number', 191)->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('fires', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('place', 255);
            $table->string('type', 255)->nullable();

            $table->string(
                'factory_number_year_of_production',
                125
            )->nullable();

            $table->string(
                'serial_label_number',
                125
            )->nullable();

            $table->date('examination_valid_from');
            $table->date('examination_valid_until');
            $table->date('regular_examination_valid_from');
            $table->string('service', 125)->nullable();
            $table->string('visible', 255)->nullable();
            $table->string('remark', 1024)->nullable();
            $table->string('action', 1024)->nullable();
            $table->json('pdf')->nullable();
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

    private function createUser(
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
                'machines',
                'fires',
            ]),

            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),

            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function fire(array $overrides = []): Fire
    {
        $id = DB::table('fires')->insertGetId(
            array_replace([
                'user_id' => 1,
                'place' => 'Hala 1',
                'type' => 'S-6',
                'factory_number_year_of_production' => 'T-001/2026',
                'serial_label_number' => 'S-001',
                'examination_valid_from' => '2026-12-18',
                'examination_valid_until' => '2027-12-18',
                'regular_examination_valid_from' => '2026-12-19',
                'service' => 'Servis',
                'visible' => 'Da',
                'remark' => 'Nedostatak',
                'action' => 'Otklonjeno',
                'pdf' => null,
                'deleted_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );

        return Fire::withTrashed()->findOrFail($id);
    }

    private function row(array $overrides = []): array
    {
        return array_values(
            array_replace([
                'place' => 'Hala 1',
                'type' => 'S-6',
                'factory' => 'T-001/2026',
                'serial' => 'S-001',
                'from' => '18.12.2026.',
                'until' => '18.12.2027.',
                'regular' => '19.12.2026.',
                'service' => 'Servis',
                'visible' => 'Da',
                'remark' => 'Nedostatak',
                'action' => 'Otklonjeno',
            ], $overrides)
        );
    }

    private function workbook(
        array $rows,
        array $headers = self::HEADERS,
        ?string $path = null
    ): string {
        if ($path === null) {
            Storage::disk('local')
                ->makeDirectory('excel-import-tests');

            $path = Storage::disk('local')->path(
                'excel-import-tests/'
                . Str::uuid()
                . '.xlsx'
            );
        }

        $book = new Spreadsheet();

        try {
            $sheet = $book->getActiveSheet();

            $sheet->setCellValue(
                'A1',
                'Test Excel import'
            );

            $sheet->setCellValue(
                'A2',
                'Header in row 4'
            );

            $sheet->setCellValue(
                'A3',
                'Data starts in row 5'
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

                    $cell =
                        Coordinate::stringFromColumnIndex(
                            $column + 1
                        )
                        . ($index + 4);

                    if (is_string($value)) {
                        $sheet->setCellValueExplicit(
                            $cell,
                            $value,
                            DataType::TYPE_STRING
                        );
                    } else {
                        $sheet->setCellValue(
                            $cell,
                            $value
                        );
                    }
                }
            }

            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $path;
    }

    private function confirm(
        string $path,
        string $mode = 'new_only'
    ): array {
        $token = $this->service->prepare(
            'fires',
            $path
        );

        return $this->service->confirm(
            'fires',
            $path,
            $token,
            $mode
        );
    }

    private function snapshot(): array
    {
        return [
            DB::table('machines')
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),

            DB::table('fires')
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),

            DB::table('activity_logs')
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),
        ];
    }

    private function assertUnchanged(array $before): void
    {
        $this->assertSame(
            $before,
            $this->snapshot()
        );
    }

    private function assertDomainError(
        callable $action,
        string $message
    ): void {
        try {
            $action();

            $this->fail(
                'Expected import rejection.'
            );
        } catch (DomainException $exception) {
            $this->assertStringContainsString(
                $message,
                $exception->getMessage()
            );
        }
    }

    private function assertForbidden(
        callable $action
    ): void {
        try {
            $action();

            $this->fail(
                'Expected HTTP 403.'
            );
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_preview_does_not_write_to_database_or_activity_log(): void
    {
        $this->fire();

        $path = $this->workbook([
            $this->row([
                'place' => 'Hala 2',
            ]),

            $this->row([
                'factory' => 'T-002',
                'serial' => 'S-002',
            ]),
        ]);

        $before = $this->snapshot();

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $preview = $this->service->current(
            $token,
            'fires'
        );

        $this->assertNotNull($preview);

        $this->assertSame(
            2,
            $preview['summary']['total']
        );

        $this->assertSame(
            1,
            $preview['summary']['created']
        );

        $this->assertSame(
            1,
            $preview['summary']['updated']
        );

        $this->assertUnchanged($before);
    }

    public function test_new_and_repeated_import_preserve_correct_owner_and_dates(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
        ], $this->confirm($path));

        $fire = Fire::query()->sole();

        $this->assertSame(
            1,
            (int) $fire->user_id
        );

        $this->assertSame(
            'T-001/2026',
            $fire->factory_number_year_of_production
        );

        $this->assertSame(
            'S-001',
            $fire->serial_label_number
        );

        $this->assertSame(
            '2026-12-18',
            $fire->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2027-12-18',
            $fire->examination_valid_until->format('Y-m-d')
        );

        $this->assertSame(
            '2026-12-19',
            $fire->regular_examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2027-03-19',
            $fire->regular_examination_valid_until->format('Y-m-d')
        );

        $this->assertSame(
            1,
            $this->confirm($path)['unchanged']
        );

        $this->assertSame(
            1,
            Fire::withTrashed()->count()
        );
    }

    public function test_either_identifier_alone_is_sufficient_and_repeat_is_safe(): void
    {
        $path = $this->workbook([
            $this->row([
                'serial' => null,
            ]),

            $this->row([
                'factory' => null,
                'serial' => 'S-002',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm($path)['created']
        );

        $this->assertSame(
            2,
            $this->confirm($path)['unchanged']
        );

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );

        $this->assertDatabaseHas('fires', [
            'factory_number_year_of_production' => 'T-001/2026',
            'serial_label_number' => null,
        ]);

        $this->assertDatabaseHas('fires', [
            'factory_number_year_of_production' => null,
            'serial_label_number' => 'S-002',
        ]);
    }

    public function test_duplicates_are_detected_by_each_identifier_separately(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'serial' => 'S-002',
            ]),

            $this->row([
                'factory' => 'T-002',
            ]),
        ]);

        $preview = $this->service->preview(
            'fires',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $this->assertSame(
            2,
            $preview->summary()['duplicates']
        );

        $this->assertSame(
            [5, 6, 7],
            array_column($preview->rows(), 'row')
        );

        $this->assertSame(
            2,
            $this->confirm($path)['skipped']
        );

        $this->assertSame(
            1,
            Fire::withTrashed()->count()
        );
    }

    public function test_rejected_duplicate_does_not_reserve_an_unused_identifier(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'serial' => 'S-002',
            ]),

            $this->row([
                'factory' => 'T-002',
                'serial' => 'S-002',
            ]),
        ]);

        $this->assertSame([
            'created' => 2,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm($path));

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_conflicting_factory_and_serial_pointing_to_two_records_are_rejected(): void
    {
        $first = $this->fire();

        $second = $this->fire([
            'factory_number_year_of_production' => 'T-002',
            'serial_label_number' => 'S-002',
        ]);

        $path = $this->workbook([
            $this->row([
                'serial' => 'S-002',
            ]),
        ]);

        $before = $this->snapshot();

        $this->assertSame(
            1,
            $this->service->preview(
                'fires',
                $path
            )->summary()['errors']
        );

        $this->assertUnchanged($before);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['skipped']
        );

        $this->assertSame(
            'S-001',
            $first->fresh()->serial_label_number
        );

        $this->assertSame(
            'S-002',
            $second->fresh()->serial_label_number
        );

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_ambiguous_existing_factory_or_serial_is_rejected(): void
    {
        $this->fire();

        $this->fire([
            'serial_label_number' => 'S-002',
        ]);

        $path = $this->workbook([
            $this->row([
                'serial' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'fires',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['skipped']
        );

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_same_existing_record_cannot_be_updated_through_two_identifiers(): void
    {
        $fire = $this->fire();

        $path = $this->workbook([
            $this->row([
                'serial' => null,
                'place' => 'Hala 2',
            ]),

            $this->row([
                'factory' => null,
                'place' => 'Hala 3',
            ]),
        ]);

        $preview = $this->service->preview(
            'fires',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['updated']
        );

        $this->assertSame(
            1,
            $preview->summary()['duplicates']
        );

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'Hala 2',
            $fire->fresh()->place
        );
    }

    public function test_archived_identifier_blocks_creation_or_update(): void
    {
        $fire = $this->fire([
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row([
                'factory' => 'T-NEW',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'fires',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['skipped']
        );

        $archived = Fire::withTrashed()->findOrFail(
            $fire->id
        );

        $this->assertTrue(
            $archived->trashed()
        );

        $this->assertSame(
            'T-001/2026',
            $archived->factory_number_year_of_production
        );

        $this->assertSame(
            1,
            Fire::withTrashed()->count()
        );
    }

    public function test_active_and_archived_records_with_conflicting_identifiers_are_rejected(): void
    {
        $first = $this->fire();

        $this->fire([
            'factory_number_year_of_production' => 'T-002',
            'serial_label_number' => 'S-002',
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row([
                'serial' => 'S-002',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'fires',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['skipped']
        );

        $this->assertSame(
            'S-001',
            $first->fresh()->serial_label_number
        );

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_missing_required_fields_and_identifiers_report_exact_row_numbers(): void
    {
        $path = $this->workbook([
            $this->row([
                'place' => null,
            ]),

            $this->row([
                'from' => null,
            ]),

            $this->row([
                'until' => null,
            ]),

            $this->row([
                'regular' => null,
            ]),

            $this->row([
                'factory' => null,
                'serial' => null,
            ]),
        ]);

        $preview = $this->service->preview(
            'fires',
            $path
        );

        $this->assertSame(
            5,
            $preview->summary()['errors']
        );

        $this->assertSame(
            [5, 6, 7, 8, 9],
            array_column($preview->rows(), 'row')
        );

        $this->assertSame(
            5,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'fires',
            0
        );
    }

    public function test_missing_header_and_missing_identifier_headers_block_confirmation(): void
    {
        $headers = self::HEADERS;

        $headers[0] = 'Invalid column';
        $headers[2] = 'Unknown identifier A';
        $headers[3] = 'Unknown identifier B';

        $path = $this->workbook(
            [$this->row()],
            $headers
        );

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $this->assertSame(
            2,
            $this->service->current(
                $token,
                'fires'
            )['summary']['file_errors']
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_only'
            ),
            'neispravnu strukturu'
        );

        $this->assertUnchanged($before);
    }

    public function test_corrected_file_imports_only_missing_record(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'factory' => 'T-002',
                'serial' => 'S-002',
                'place' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $path = $this->workbook([
            $this->row(),

            $this->row([
                'factory' => 'T-002',
                'serial' => 'S-002',
                'place' => 'Hala 2',
            ]),
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 0,
        ], $this->confirm($path));

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_legacy_combined_remark_and_action_header_is_supported(): void
    {
        $headers = self::HEADERS;

        $headers[9] =
            'Uočeni nedostaci/Postupci otklanjanja';

        $rows = [
            $this->row([
                'remark' => 'Combined comment',
                'action' => null,
            ]),
        ];

        $this->assertSame(
            1,
            $this->confirm(
                $this->workbook(
                    $rows,
                    $headers
                )
            )['created']
        );

        $fire = Fire::query()->sole();

        $this->assertSame(
            'Combined comment',
            $fire->remark
        );

        $this->assertNull(
            $fire->action
        );
    }

    public function test_duplicate_header_alias_is_a_file_error(): void
    {
        $headers = array_merge(
            self::HEADERS,
            ['Tvornički broj']
        );

        $path = $this->workbook(
            [$this->row()],
            $headers
        );

        $preview = $this->service->preview(
            'fires',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->assertSame(
            0,
            $preview->summary()['created']
        );
    }

    public function test_invalid_text_calendar_and_reversed_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'from' => '31.02.2027.',
            ]),

            $this->row([
                'until' => '17.12.2026.',
            ]),

            $this->row([
                'regular' => '29.02.2027.',
            ]),

            $this->row([
                'from' => 'tomorrow',
            ]),
        ]);

        $this->assertSame(
            4,
            $this->service->preview(
                'fires',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            4,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'fires',
            0
        );
    }

    public function test_excel_numeric_dates_and_valid_leap_date_are_preserved(): void
    {
        $path = $this->workbook([
            $this->row([
                'from' => Date::PHPToExcel(
                    new \DateTimeImmutable('2028-02-29')
                ),

                'until' => '28.02.2029.',
                'regular' => '29.02.2028.',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $fire = Fire::query()->sole();

        $this->assertSame(
            '2028-02-29',
            $fire->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2029-02-28',
            $fire->examination_valid_until->format('Y-m-d')
        );

        $this->assertSame(
            '2028-02-29',
            $fire->regular_examination_valid_from->format('Y-m-d')
        );
    }

    public function test_new_only_skips_update_and_leaves_existing_record_unchanged(): void
    {
        $fire = $this->fire();

        $path = $this->workbook([
            $this->row([
                'place' => 'Hala 2',
            ]),

            $this->row([
                'factory' => 'T-002',
                'serial' => 'S-002',
            ]),
        ]);

        $counts = $this->confirm($path);

        $this->assertSame(
            1,
            $counts['created']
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
            'Hala 1',
            $fire->fresh()->place
        );
    }

    public function test_update_via_factory_can_change_serial_and_preserves_empty_optional_data(): void
    {
        $fire = $this->fire([
            'pdf' => json_encode([
                'fires/test.pdf',
            ]),
        ]);

        $path = $this->workbook([
            $this->row([
                'place' => 'Hala 2',
                'serial' => 'S-NEW',
                'type' => null,
                'service' => null,
                'remark' => null,
                'action' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $fire->refresh();

        $this->assertSame(
            'S-NEW',
            $fire->serial_label_number
        );

        $this->assertSame(
            'Hala 2',
            $fire->place
        );

        $this->assertSame(
            'Servis',
            $fire->service
        );

        $this->assertSame(
            'S-6',
            $fire->type
        );

        $this->assertSame(
            'Nedostatak',
            $fire->remark
        );

        $this->assertSame(
            'Otklonjeno',
            $fire->action
        );

        $this->assertSame(
            ['fires/test.pdf'],
            $fire->pdf
        );

        $this->assertSame(
            1,
            Fire::withTrashed()->count()
        );
    }

    public function test_update_via_serial_can_change_factory_and_preserves_blank_serial(): void
    {
        $fire = $this->fire();

        $path = $this->workbook([
            $this->row([
                'factory' => 'T-NEW',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'T-NEW',
            $fire->fresh()->factory_number_year_of_production
        );

        $path = $this->workbook([
            $this->row([
                'factory' => 'T-NEW',
                'serial' => null,
                'place' => 'Hala 2',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'S-001',
            $fire->fresh()->serial_label_number
        );
    }

    public function test_other_organization_identifiers_do_not_match_or_block_own_import(): void
    {
        $foreign = $this->fire([
            'user_id' => 2,
            'place' => 'Foreign',
        ]);

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['created']
        );

        $this->assertSame(
            'Foreign',
            $foreign->fresh()->place
        );

        $this->assertDatabaseHas('fires', [
            'user_id' => 1,
            'serial_label_number' => 'S-001',
        ]);

        $this->assertSame(
            2,
            Fire::withTrashed()->count()
        );
    }

    public function test_subuser_import_belongs_to_owner_and_logs_actor(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'fires' => [
                        'view',
                        'create',
                    ],
                ]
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

        $this->assertDatabaseHas('fires', [
            'user_id' => 1,
            'serial_label_number' => 'S-001',
        ]);

        $this->assertDatabaseMissing('fires', [
            'user_id' => 3,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'Vatrogasni aparati',
            'action' => 'import',
            'user_id' => 3,
            'owner_id' => 1,
        ]);
    }

    public function test_create_permission_for_machines_does_not_authorize_fire_import(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'machines' => [
                        'view',
                        'create',
                    ],

                    'fires' => [
                        'view',
                    ],
                ]
            )
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $before = $this->snapshot();

        $this->assertForbidden(
            fn () => $this->service->prepare(
                'fires',
                $path
            )
        );

        $this->assertUnchanged($before);
    }

    public function test_without_update_permission_update_confirmation_is_rejected(): void
    {
        $this->fire();

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'fires' => [
                        'view',
                        'create',
                    ],
                ]
            )
        );

        $path = $this->workbook([
            $this->row([
                'place' => 'Hala 2',
            ]),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $before = $this->snapshot();

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertUnchanged($before);
    }

    public function test_changed_record_invalidates_preview(): void
    {
        $fire = $this->fire();

        $path = $this->workbook([
            $this->row([
                'place' => 'Excel change',
            ]),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        DB::table('fires')
            ->where('id', $fire->id)
            ->update([
                'place' => 'Manual change',
            ]);

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_and_update'
            ),
            'Podaci su promijenjeni nakon pregleda'
        );

        $this->assertUnchanged($before);
    }

    public function test_changed_file_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $this->workbook(
            [
                $this->row([
                    'place' => 'Changed Excel',
                ]),
            ],
            self::HEADERS,
            $path
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_only'
            ),
            'Excel datoteka je promijenjena'
        );

        $this->assertUnchanged($before);
    }

    public function test_preview_is_bound_to_actor_and_owner(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $before = $this->snapshot();

        Auth::setUser(
            User::findOrFail(2)
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'fires'
            )
        );

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_only'
            ),
            'Pregled je istekao'
        );

        $this->assertUnchanged($before);
    }

    public function test_machine_and_fire_previews_are_independent_and_tokens_not_interchangeable(): void
    {
        $machinePath = $this->workbook(
            [
                [
                    'Machine A',
                    'M-001',
                    '18.12.2026.',
                    '18.12.2029.',
                    'Hala 1',
                ],
            ],
            self::MACHINE_HEADERS
        );

        $firePath = $this->workbook([
            $this->row(),
        ]);

        $machineToken = $this->service->prepare(
            'machines',
            $machinePath
        );

        $fireToken = $this->service->prepare(
            'fires',
            $firePath
        );

        $this->assertNotNull(
            $this->service->current(
                $machineToken
            )
        );

        $this->assertNotNull(
            $this->service->current(
                $fireToken,
                'fires'
            )
        );

        $this->assertNull(
            $this->service->current(
                $machineToken,
                'fires'
            )
        );

        $this->assertNull(
            $this->service->current(
                $fireToken
            )
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $firePath,
                $machineToken,
                'new_only'
            ),
            'Pregled je istekao'
        );

        $this->assertUnchanged($before);

        $this->assertSame(
            1,
            $this->service->confirm(
                'fires',
                $firePath,
                $fireToken,
                'new_only'
            )['created']
        );

        $this->assertNotNull(
            $this->service->current(
                $machineToken
            )
        );

        $this->assertNull(
            $this->service->current(
                $fireToken,
                'fires'
            )
        );

        $this->assertSame(
            1,
            $this->service->confirm(
                'machines',
                $machinePath,
                $machineToken,
                'new_only'
            )['created']
        );

        $this->assertSame(
            1,
            Machine::query()->count()
        );

        $this->assertSame(
            1,
            Fire::query()->count()
        );
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $before = $this->snapshot();

        $this->travel(16)->minutes();

        try {
            $this->assertNull(
                $this->service->current(
                    $token,
                    'fires'
                )
            );

            $this->assertDomainError(
                fn () => $this->service->confirm(
                    'fires',
                    $path,
                    $token,
                    'new_only'
                ),
                'Pregled je istekao'
            );

            $this->assertUnchanged($before);
        } finally {
            $this->travelBack();
        }
    }

    public function test_confirmed_import_logs_correct_counts_once_and_token_is_consumed(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row(),

            $this->row([
                'place' => null,
            ]),
        ]);

        $token = $this->service->prepare(
            'fires',
            $path
        );

        $this->service->confirm(
            'fires',
            $path,
            $token,
            'new_only'
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'fires'
            )
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'fires',
                $path,
                $token,
                'new_only'
            ),
            'Pregled je istekao'
        );

        $this->assertUnchanged($before);

        $logs = DB::table('activity_logs')
            ->where(
                'module',
                'Vatrogasni aparati'
            )
            ->where(
                'action',
                'import'
            )
            ->get();

        $this->assertCount(
            1,
            $logs
        );

        $this->assertStringContainsString(
            'Ukupno obrađeno: 3.',
            $logs->first()->description
        );

        $this->assertStringContainsString(
            'Dodano: 1.',
            $logs->first()->description
        );

        $this->assertStringContainsString(
            'Preskočeno: 2.',
            $logs->first()->description
        );
    }
}