<?php

namespace Tests\Feature;

use App\Imports\MiscellaneousImport;
use App\Models\Category;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class MiscellaneousExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private const HEADERS = [
        'Naziv',
        'Kategorija',
        'Ispitao',
        'Broj izvještaja',
        'Vrijedi od',
        'Vrijedi do',
        'Napomena',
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

        Schema::create('categories', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('name', 256);
            $table->timestamps();

            $table->unique([
                'user_id',
                'name',
            ]);
        });

        Schema::create('miscellaneouses', function (Blueprint $table): void {
            $table->id();

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('category_id')
                ->nullable()
                ->constrained('categories')
                ->restrictOnDelete();

            $table->string('name', 512);
            $table->string('examiner', 256)->nullable();
            $table->string('report_number', 191)->nullable();
            $table->date('examination_valid_from');
            $table->date('examination_valid_until');
            $table->string('remark', 1024)->nullable();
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
                'miscellaneous',
                'categories',
            ]),

            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),

            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function category(
        string $name = 'Električne instalacije',
        int $ownerId = 1
    ): Category {
        $id = DB::table('categories')->insertGetId([
            'user_id' => $ownerId,
            'name' => $name,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Category::query()->findOrFail($id);
    }

    private function examination(
        Category $category,
        array $overrides = []
    ): Miscellaneous {
        $id = DB::table('miscellaneouses')->insertGetId(
            array_replace([
                'user_id' => $category->user_id,
                'category_id' => $category->id,
                'name' => 'Ispitivanje A',
                'examiner' => 'Ispitivač',
                'report_number' => 'IZV-001',
                'examination_valid_from' => '2026-12-18',
                'examination_valid_until' => '2027-12-18',
                'remark' => 'Napomena',
                'pdf' => null,
                'deleted_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ], $overrides)
        );

        return Miscellaneous::withTrashed()->findOrFail($id);
    }

    private function row(array $overrides = []): array
    {
        return array_values(
            array_replace([
                'name' => 'Ispitivanje A',
                'category' => 'Električne instalacije',
                'examiner' => 'Ispitivač',
                'report' => 'IZV-001',
                'from' => '18.12.2026.',
                'until' => '18.12.2027.',
                'remark' => 'Napomena',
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
            'miscellaneous',
            $path
        );

        return $this->service->confirm(
            'miscellaneous',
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

            DB::table('categories')
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),

            DB::table('miscellaneouses')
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

    public function test_preview_does_not_create_categories_records_or_logs(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Ispitivanje B',
            ]),
        ]);

        $before = $this->snapshot();

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $preview = $this->service->current(
            $token,
            'miscellaneous'
        );

        $this->assertNotNull($preview);

        $this->assertSame(
            2,
            $preview['summary']['created']
        );

        $this->assertUnchanged($before);
    }

    public function test_confirm_creates_shared_category_only_once_and_repeat_is_safe(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Ispitivanje B',
                'report' => 'IZV-002',
            ]),
        ]);

        $this->assertSame([
            'created' => 2,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
        ], $this->confirm($path));

        $category = Category::query()->sole();

        $this->assertSame(
            1,
            (int) $category->user_id
        );

        $this->assertSame(
            'Električne instalacije',
            $category->name
        );

        $this->assertSame(
            2,
            Miscellaneous::where(
                'category_id',
                $category->id
            )->count()
        );

        $this->assertSame(
            2,
            Miscellaneous::where('user_id', 1)->count()
        );

        $this->assertSame(
            2,
            $this->confirm($path)['unchanged']
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            2
        );
    }

    public function test_existing_category_is_reused_and_dates_are_preserved(): void
    {
        $category = $this->category();

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $record = Miscellaneous::query()->sole();

        $this->assertSame(
            (int) $category->id,
            (int) $record->category_id
        );

        $this->assertSame(
            '2026-12-18',
            $record->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2027-12-18',
            $record->examination_valid_until->format('Y-m-d')
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );
    }

    public function test_duplicate_new_rows_are_reported_with_excel_row_number(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'report' => 'IZV-001',
                'remark' => 'Druga napomena',
            ]),
        ]);

        $preview = $this->service->preview(
            'miscellaneous',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $this->assertSame(
            1,
            $preview->summary()['duplicates']
        );

        $this->assertSame(
            [5, 6],
            array_column($preview->rows(), 'row')
        );

        $this->assertSame(
            1,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            1
        );
    }

    public function test_same_name_in_two_categories_is_not_a_duplicate(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'category' => 'Ventilacija',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseCount(
            'categories',
            2
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            2
        );

        $this->assertSame(
            2,
            $this->confirm($path)['unchanged']
        );
    }

    public function test_existing_records_with_same_name_can_be_resolved_by_report(): void
    {
        $category = $this->category();

        $first = $this->examination(
            $category
        );

        $second = $this->examination(
            $category,
            [
                'report_number' => 'IZV-002',
            ]
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena A',
            ]),

            $this->row([
                'report' => 'IZV-002',
                'remark' => 'Promjena B',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'Promjena A',
            $first->fresh()->remark
        );

        $this->assertSame(
            'Promjena B',
            $second->fresh()->remark
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            2
        );
    }

    public function test_existing_records_with_same_report_can_be_resolved_by_dates(): void
    {
        $category = $this->category();

        $first = $this->examination(
            $category
        );

        $second = $this->examination(
            $category,
            [
                'examination_valid_from' => '2025-12-18',
                'examination_valid_until' => '2026-12-18',
            ]
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena A',
            ]),

            $this->row([
                'from' => '18.12.2025.',
                'until' => '18.12.2026.',
                'remark' => 'Promjena B',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'Promjena A',
            $first->fresh()->remark
        );

        $this->assertSame(
            'Promjena B',
            $second->fresh()->remark
        );
    }

    public function test_ambiguous_existing_records_are_not_updated(): void
    {
        $category = $this->category();

        $this->examination($category);
        $this->examination($category);

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena',
            ]),
        ]);

        $preview = $this->service->preview(
            'miscellaneous',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['skipped']
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            2
        );

        $this->assertSame(
            2,
            Miscellaneous::where(
                'remark',
                'Napomena'
            )->count()
        );
    }

    public function test_same_existing_record_cannot_be_updated_twice(): void
    {
        $record = $this->examination(
            $this->category()
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Prva promjena',
            ]),

            $this->row([
                'remark' => 'Druga promjena',
            ]),
        ]);

        $this->assertSame([
            'created' => 0,
            'updated' => 1,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm(
            $path,
            'new_and_update'
        ));

        $this->assertSame(
            'Prva promjena',
            $record->fresh()->remark
        );
    }

    public function test_archived_record_is_not_updated_restored_or_duplicated(): void
    {
        $record = $this->examination(
            $this->category(),
            [
                'deleted_at' => now(),
            ]
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'miscellaneous',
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

        $archived = Miscellaneous::withTrashed()
            ->findOrFail($record->id);

        $this->assertTrue(
            $archived->trashed()
        );

        $this->assertSame(
            'Napomena',
            $archived->remark
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            1
        );
    }

    public function test_active_and_archived_records_are_resolved_without_restoring_archive(): void
    {
        $category = $this->category();

        $active = $this->examination(
            $category
        );

        $archived = $this->examination(
            $category,
            [
                'report_number' => 'IZV-002',
                'deleted_at' => now(),
            ]
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena A',
            ]),

            $this->row([
                'report' => 'IZV-002',
                'remark' => 'Promjena B',
            ]),
        ]);

        $this->assertSame([
            'created' => 0,
            'updated' => 1,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm(
            $path,
            'new_and_update'
        ));

        $this->assertSame(
            'Promjena A',
            $active->fresh()->remark
        );

        $archived->refresh();

        $this->assertTrue(
            $archived->trashed()
        );

        $this->assertSame(
            'Napomena',
            $archived->remark
        );
    }

    public function test_missing_required_fields_are_reported_without_creating_categories(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => null,
            ]),

            $this->row([
                'category' => null,
            ]),

            $this->row([
                'from' => null,
            ]),

            $this->row([
                'until' => null,
            ]),
        ]);

        $preview = $this->service->preview(
            'miscellaneous',
            $path
        );

        $this->assertSame(
            4,
            $preview->summary()['errors']
        );

        $this->assertSame(
            [5, 6, 7, 8],
            array_column($preview->rows(), 'row')
        );

        $this->assertSame(
            4,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'categories',
            0
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            0
        );
    }

    public function test_missing_and_duplicate_headers_block_entire_import(): void
    {
        $headers = self::HEADERS;

        $headers[0] = 'Invalid column';
        $headers[] = 'Broj izvestaja';

        $path = $this->workbook(
            [$this->row()],
            $headers
        );

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $before = $this->snapshot();

        $this->assertSame(
            2,
            $this->service->current(
                $token,
                'miscellaneous'
            )['summary']['file_errors']
        );

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            ),
            'neispravnu strukturu'
        );

        $this->assertUnchanged($before);
    }

    public function test_length_limits_are_rejected_before_category_creation(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => str_repeat('A', 513),
            ]),

            $this->row([
                'category' => str_repeat('A', 257),
            ]),

            $this->row([
                'examiner' => str_repeat('A', 257),
            ]),

            $this->row([
                'report' => str_repeat('A', 192),
            ]),

            $this->row([
                'remark' => str_repeat('A', 1025),
            ]),
        ]);

        $this->assertSame(
            5,
            $this->service->preview(
                'miscellaneous',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            5,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'categories',
            0
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            0
        );
    }

    public function test_invalid_calendar_and_reversed_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'from' => '31.02.2027.',
            ]),

            $this->row([
                'until' => '17.12.2026.',
            ]),

            $this->row([
                'from' => '29.02.2027.',
            ]),

            $this->row([
                'from' => 'tomorrow',
            ]),
        ]);

        $this->assertSame(
            4,
            $this->service->preview(
                'miscellaneous',
                $path
            )->summary()['errors']
        );

        $this->assertSame(
            4,
            $this->confirm($path)['skipped']
        );

        $this->assertDatabaseCount(
            'categories',
            0
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            0
        );
    }

    public function test_numeric_excel_date_and_valid_leap_date_are_preserved(): void
    {
        $path = $this->workbook([
            $this->row([
                'from' => Date::PHPToExcel(
                    new \DateTimeImmutable('2028-02-29')
                ),

                'until' => '28.02.2029.',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $record = Miscellaneous::query()->sole();

        $this->assertSame(
            '2028-02-29',
            $record->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2029-02-28',
            $record->examination_valid_until->format('Y-m-d')
        );
    }

    public function test_corrected_file_imports_only_missing_records_and_categories(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Ispitivanje B',
                'category' => 'Ventilacija',
                'until' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );

        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Ispitivanje B',
                'category' => 'Ventilacija',
            ]),
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 0,
        ], $this->confirm($path));

        $this->assertDatabaseCount(
            'categories',
            2
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            2
        );
    }

    public function test_new_only_does_not_update_existing_record(): void
    {
        $record = $this->examination(
            $this->category()
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Promjena',
            ]),

            $this->row([
                'name' => 'Ispitivanje B',
            ]),
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm($path));

        $this->assertSame(
            'Napomena',
            $record->fresh()->remark
        );
    }

    public function test_update_preserves_empty_optional_data_pdf_and_identity(): void
    {
        $category = $this->category();

        $record = $this->examination(
            $category,
            [
                'pdf' => json_encode([
                    'miscellaneouses/test.pdf',
                ]),
            ]
        );

        $path = $this->workbook([
            $this->row([
                'examiner' => null,
                'report' => null,
                'remark' => null,
                'until' => '18.12.2028.',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $record->refresh();

        $this->assertSame(
            'Ispitivanje A',
            $record->name
        );

        $this->assertSame(
            (int) $category->id,
            (int) $record->category_id
        );

        $this->assertSame(
            1,
            (int) $record->user_id
        );

        $this->assertSame(
            'Ispitivač',
            $record->examiner
        );

        $this->assertSame(
            'IZV-001',
            $record->report_number
        );

        $this->assertSame(
            'Napomena',
            $record->remark
        );

        $this->assertSame(
            ['miscellaneouses/test.pdf'],
            $record->pdf
        );

        $this->assertSame(
            '2028-12-18',
            $record->examination_valid_until->format('Y-m-d')
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            1
        );
    }

    public function test_other_organization_categories_and_records_are_never_reused(): void
    {
        $foreignCategory = $this->category(
            'Električne instalacije',
            2
        );

        $foreign = $this->examination(
            $foreignCategory,
            [
                'remark' => 'Foreign',
            ]
        );

        $this->assertSame(
            1,
            $this->confirm(
                $this->workbook([
                    $this->row(),
                ])
            )['created']
        );

        $own = Miscellaneous::where(
            'user_id',
            1
        )->sole();

        $this->assertNotEquals(
            $foreignCategory->id,
            $own->category_id
        );

        $this->assertSame(
            1,
            (int) $own->category->user_id
        );

        $this->assertSame(
            'Foreign',
            $foreign->fresh()->remark
        );

        $this->assertDatabaseCount(
            'categories',
            2
        );
    }

    public function test_subuser_without_category_create_can_use_own_existing_category_only(): void
    {
        $category = $this->category();

        $this->category(
            'Ventilacija',
            2
        );

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'miscellaneous' => [
                        'view',
                        'create',
                        'update',
                    ],

                    'categories' => [
                        'view',
                    ],
                ]
            )
        );

        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Ispitivanje B',
                'category' => 'Ventilacija',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'miscellaneous',
                $path
            )->summary()['errors']
        );

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm($path));

        $this->assertDatabaseHas(
            'miscellaneouses',
            [
                'user_id' => 1,
                'category_id' => $category->id,
            ]
        );

        $this->assertDatabaseMissing(
            'categories',
            [
                'user_id' => 1,
                'name' => 'Ventilacija',
            ]
        );
    }

    public function test_subuser_with_category_create_creates_for_owner_and_logs_actor(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'miscellaneous' => [
                        'view',
                        'create',
                        'update',
                    ],

                    'categories' => [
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

        $this->assertDatabaseHas(
            'categories',
            [
                'user_id' => 1,
                'name' => 'Električne instalacije',
            ]
        );

        $this->assertDatabaseHas(
            'miscellaneouses',
            [
                'user_id' => 1,
                'name' => 'Ispitivanje A',
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'module' => 'Ostala ispitivanja',
                'action' => 'import',
                'user_id' => 3,
                'owner_id' => 1,
            ]
        );
    }

    public function test_both_create_and_update_permissions_are_required(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $before = $this->snapshot();

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'miscellaneous' => [
                        'view',
                        'create',
                    ],

                    'categories' => [
                        'view',
                        'create',
                    ],
                ]
            )
        );

        $this->assertForbidden(
            fn () => $this->service->prepare(
                'miscellaneous',
                $path
            )
        );

        Auth::setUser(
            $this->createUser(
                4,
                'org_user',
                1,
                [
                    'miscellaneous' => [
                        'view',
                        'update',
                    ],
                ]
            )
        );

        $this->assertForbidden(
            fn () => $this->service->prepare(
                'miscellaneous',
                $path
            )
        );

        $this->assertUnchanged($before);
    }

    public function test_revoked_category_permission_invalidates_preview(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'miscellaneous' => [
                        'view',
                        'create',
                        'update',
                    ],

                    'categories' => [
                        'view',
                        'create',
                    ],
                ]
            )
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        DB::table('users')
            ->where('id', 3)
            ->update([
                'module_permissions' => json_encode([
                    'miscellaneous' => [
                        'view',
                        'create',
                        'update',
                    ],

                    'categories' => [
                        'view',
                    ],
                ]),
            ]);

        Auth::setUser(
            User::findOrFail(3)
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            ),
            'Podaci su promijenjeni nakon pregleda'
        );

        $this->assertUnchanged($before);
    }

    public function test_category_created_after_preview_invalidates_confirmation(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $this->category();

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            ),
            'Podaci su promijenjeni nakon pregleda'
        );

        $this->assertUnchanged($before);
    }

    public function test_changed_database_record_invalidates_preview(): void
    {
        $record = $this->examination(
            $this->category()
        );

        $path = $this->workbook([
            $this->row([
                'remark' => 'Excel change',
            ]),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        DB::table('miscellaneouses')
            ->where('id', $record->id)
            ->update([
                'remark' => 'Manual change',
            ]);

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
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
            'miscellaneous',
            $path
        );

        $this->workbook(
            [
                $this->row([
                    'remark' => 'Changed',
                ]),
            ],
            self::HEADERS,
            $path
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            ),
            'Excel datoteka je promijenjena'
        );

        $this->assertUnchanged($before);
    }

    public function test_token_cannot_be_used_by_another_user_or_after_expiry(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $before = $this->snapshot();

        Auth::setUser(
            User::findOrFail(2)
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'miscellaneous'
            )
        );

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            ),
            'Pregled je istekao'
        );

        Auth::setUser(
            User::findOrFail(1)
        );

        $this->travel(16)->minutes();

        try {
            $this->assertNull(
                $this->service->current(
                    $token,
                    'miscellaneous'
                )
            );

            $this->assertDomainError(
                fn () => $this->service->confirm(
                    'miscellaneous',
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

    public function test_cross_module_tokens_are_independent(): void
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

        $miscPath = $this->workbook([
            $this->row(),
        ]);

        $machineToken = $this->service->prepare(
            'machines',
            $machinePath
        );

        $miscToken = $this->service->prepare(
            'miscellaneous',
            $miscPath
        );

        $this->assertNotNull(
            $this->service->current(
                $machineToken
            )
        );

        $this->assertNotNull(
            $this->service->current(
                $miscToken,
                'miscellaneous'
            )
        );

        $this->assertNull(
            $this->service->current(
                $machineToken,
                'miscellaneous'
            )
        );

        $this->assertNull(
            $this->service->current(
                $miscToken
            )
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
                $miscPath,
                $machineToken,
                'new_only'
            ),
            'Pregled je istekao'
        );

        $this->assertUnchanged($before);

        $this->assertSame(
            1,
            $this->service->confirm(
                'miscellaneous',
                $miscPath,
                $miscToken,
                'new_only'
            )['created']
        );

        $this->assertNotNull(
            $this->service->current(
                $machineToken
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
            Miscellaneous::query()->count()
        );
    }

    public function test_failed_insert_rolls_back_records_categories_and_logs(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Rollback test',
                'category' => 'Ventilacija',
            ]),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $before = $this->snapshot();

        /*
         * Namjerno izazivamo grešku pri spremanju
         * drugog zapisa, isključivo u testnoj
         * SQLite bazi u memoriji.
         */
        DB::unprepared(
            "CREATE TRIGGER fail_miscellaneous_test
             BEFORE INSERT ON miscellaneouses
             WHEN NEW.name = 'Rollback test'
             BEGIN
                 SELECT RAISE(ABORT, 'Test rollback');
             END"
        );

        try {
            $this->service->confirm(
                'miscellaneous',
                $path,
                $token,
                'new_only'
            );

            $this->fail(
                'Expected database failure.'
            );
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'Test rollback',
                $exception->getMessage()
            );
        } finally {
            DB::unprepared(
                'DROP TRIGGER fail_miscellaneous_test'
            );
        }

        $this->assertUnchanged($before);

        $this->assertDatabaseCount(
            'categories',
            0
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            0
        );
    }

    public function test_confirmed_token_is_consumed_and_import_is_logged_once(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row(),

            $this->row([
                'name' => null,
            ]),
        ]);

        $token = $this->service->prepare(
            'miscellaneous',
            $path
        );

        $this->service->confirm(
            'miscellaneous',
            $path,
            $token,
            'new_only'
        );

        $before = $this->snapshot();

        $this->assertNull(
            $this->service->current(
                $token,
                'miscellaneous'
            )
        );

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'miscellaneous',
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
                'Ostala ispitivanja'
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

    public function test_original_direct_import_remains_compatible(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $import = new MiscellaneousImport();

        Excel::import(
            $import,
            $path
        );

        $this->assertSame(
            1,
            $import->created
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            1
        );

        $repeat = new MiscellaneousImport();

        Excel::import(
            $repeat,
            $path
        );

        $this->assertSame(
            1,
            $repeat->unchanged
        );

        $this->assertDatabaseCount(
            'categories',
            1
        );

        $this->assertDatabaseCount(
            'miscellaneouses',
            1
        );
    }

    public function test_same_name_and_category_with_different_reports_are_imported(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => 'Mosna dizalica',
                'category' => 'SERVIS DIZALICA',
                'examiner' => null,
                'report' => 'RO-16/2023/22318/cf',
                'from' => '19.09.2024.',
                'until' => '22.09.2026.',
                'remark' => 'T3',
            ]),
            $this->row([
                'name' => 'Mosna dizalica',
                'category' => 'SERVIS DIZALICA',
                'examiner' => null,
                'report' => 'RO-16/2023/22357/a7',
                'from' => '19.09.2024.',
                'until' => '22.09.2026.',
                'remark' => 'T1',
            ]),
            $this->row([
                'name' => 'Mosna dizalica',
                'category' => 'SERVIS DIZALICA',
                'examiner' => null,
                'report' => 'RO-16/2023/22209/11',
                'from' => '19.09.2024.',
                'until' => '22.09.2026.',
                'remark' => 'T2',
            ]),
        ]);

        $preview = $this->service->preview('miscellaneous', $path);

        $this->assertSame(3, $preview->summary()['created']);
        $this->assertSame(0, $preview->summary()['duplicates']);
        $this->assertDatabaseCount('categories', 0);
        $this->assertDatabaseCount('miscellaneouses', 0);

        $this->assertSame(3, $this->confirm($path)['created']);

        $category = Category::query()->sole();

        foreach ([
            'RO-16/2023/22318/cf' => 'T3',
            'RO-16/2023/22357/a7' => 'T1',
            'RO-16/2023/22209/11' => 'T2',
        ] as $report => $remark) {
            $this->assertDatabaseHas('miscellaneouses', [
                'user_id' => 1,
                'category_id' => $category->id,
                'name' => 'Mosna dizalica',
                'report_number' => $report,
                'remark' => $remark,
            ]);
        }

        $this->assertSame(3, $this->confirm($path)['unchanged']);
        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseCount('miscellaneouses', 3);
    }

    public function test_new_report_does_not_update_existing_record_with_same_name_and_dates(): void
    {
        $category = $this->category();
        $record = $this->examination($category, [
            'pdf' => json_encode(['miscellaneouses/old.pdf']),
        ]);

        $path = $this->workbook([
            $this->row([
                'report' => 'IZV-002',
                'remark' => 'Drugo ispitivanje',
            ]),
        ]);

        $counts = $this->confirm($path, 'new_and_update');

        $this->assertSame(1, $counts['created']);
        $this->assertSame(0, $counts['updated']);
        $this->assertSame('IZV-001', $record->fresh()->report_number);
        $this->assertSame('Napomena', $record->fresh()->remark);
        $this->assertSame(['miscellaneouses/old.pdf'], $record->fresh()->pdf);
        $this->assertDatabaseHas('miscellaneouses', [
            'category_id' => $category->id,
            'report_number' => 'IZV-002',
            'remark' => 'Drugo ispitivanje',
        ]);
        $this->assertDatabaseCount('miscellaneouses', 2);
    }

    public function test_unmatched_report_does_not_select_another_report_by_dates(): void
    {
        $category = $this->category();
        $first = $this->examination($category);
        $second = $this->examination($category, [
            'report_number' => 'IZV-002',
            'examination_valid_from' => '2025-12-18',
            'examination_valid_until' => '2026-12-18',
        ]);

        $path = $this->workbook([
            $this->row(['report' => 'IZV-003']),
        ]);

        $counts = $this->confirm($path, 'new_and_update');

        $this->assertSame(1, $counts['created']);
        $this->assertSame(0, $counts['updated']);
        $this->assertSame('IZV-001', $first->fresh()->report_number);
        $this->assertSame('IZV-002', $second->fresh()->report_number);
        $this->assertDatabaseCount('miscellaneouses', 3);
    }

    public function test_archived_record_blocks_only_matching_report(): void
    {
        $category = $this->category();
        $archived = $this->examination($category, [
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row(),
            $this->row(['report' => 'IZV-002']),
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm($path, 'new_and_update'));

        $this->assertTrue(
            Miscellaneous::withTrashed()->findOrFail($archived->id)->trashed()
        );
        $this->assertDatabaseHas('miscellaneouses', [
            'report_number' => 'IZV-002',
            'deleted_at' => null,
        ]);
        $this->assertDatabaseCount('miscellaneouses', 2);
    }

    public function test_missing_reports_are_duplicates_and_missing_record_is_preferred(): void
    {
        $path = $this->workbook([
            $this->row(['report' => 'IZV-001']),
            $this->row(['report' => null]),
            $this->row(['report' => '-']),
        ]);

        $preview = $this->service->preview('miscellaneous', $path);

        $this->assertSame(2, $preview->summary()['created']);
        $this->assertSame(1, $preview->summary()['duplicates']);
        $this->assertSame(2, $this->confirm($path)['created']);

        $numbered = Miscellaneous::where('report_number', 'IZV-001')->sole();
        $missing = Miscellaneous::whereNull('report_number')->sole();

        $updatePath = $this->workbook([
            $this->row([
                'report' => '—',
                'remark' => 'Promjena bez broja',
            ]),
        ]);

        $this->assertSame(1, $this->confirm($updatePath, 'new_and_update')['updated']);
        $this->assertSame('Napomena', $numbered->fresh()->remark);
        $this->assertSame('Promjena bez broja', $missing->fresh()->remark);
        $this->assertNull($missing->fresh()->report_number);
        $this->assertDatabaseCount('miscellaneouses', 2);
    }

    public function test_direct_import_keeps_different_reports_as_separate_records(): void
    {
        $path = $this->workbook([
            $this->row(),
            $this->row(['report' => 'IZV-002']),
        ]);

        $import = new MiscellaneousImport();
        Excel::import($import, $path);

        $this->assertSame(2, $import->created);
        $this->assertSame(0, $import->updated);
        $this->assertDatabaseCount('miscellaneouses', 2);

        $repeat = new MiscellaneousImport();
        Excel::import($repeat, $path);

        $this->assertSame(2, $repeat->unchanged);
        $this->assertDatabaseCount('miscellaneouses', 2);
    }
}