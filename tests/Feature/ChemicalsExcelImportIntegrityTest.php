<?php

namespace Tests\Feature;

use App\Imports\ChemicalsImport;
use App\Models\ActivityLog;
use App\Models\Chemical;
use App\Models\User;
use App\Services\ExcelImport\ExcelImportService;
use DateTimeImmutable;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ChemicalsExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private const HEADERS = [
        'Ime proizvoda',
        'CAS broj',
        'UFI broj',
        'Piktogrami',
        'H oznake',
        'P oznake',
        'Mjesto upotrebe',
        'Količina (kg/l)',
        'GVI/KGVI',
        'VOC',
        'STL/HZJZ',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Zaštita stvarne baze.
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
            throw new \RuntimeException(
                'Unsafe test database configuration.'
            );
        }

        if (
            DB::connection()->getDriverName()
            !== 'sqlite'
        ) {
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

        $this->service =
            app(ExcelImportService::class);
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
                $table->unsignedBigInteger('storage_quota_mb')->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'chemicals',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->restrictOnDelete();

                $table->string(
                    'product_name',
                    191
                );

                $table->string(
                    'cas_number',
                    191
                )->nullable();

                $table->string(
                    'ufi_number',
                    191
                )->nullable();

                $table->json(
                    'hazard_pictograms'
                )->nullable();

                $table->text(
                    'h_statements'
                )->nullable();

                $table->text(
                    'p_statements'
                )->nullable();

                $table->string(
                    'usage_location',
                    191
                )->nullable();

                $table->string(
                    'annual_quantity',
                    191
                )->nullable();

                $table->string(
                    'gvi_kgvi',
                    191
                )->nullable();

                $table->string(
                    'voc',
                    191
                )->nullable();

                $table->date(
                    'stl_hzjz'
                )->nullable();

                $table->json(
                    'attachments'
                )->nullable();

                $table->timestamps();
                $table->softDeletes();

                $table->index([
                    'user_id',
                    'deleted_at',
                ]);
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
    }

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null,
        array $modules = ['chemicals']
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

            /*
             * Organizaciji mora biti omogućen
             * modul Kemikalije.
             */
            'quick_actions' => json_encode(
                $modules
            ),

            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),

            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function chemical(
        array $overrides = []
    ): Chemical {
        $id = DB::table('chemicals')->insertGetId(
            array_replace([
                'user_id' => 1,
                'product_name' => 'Test kemikalija A',
                'cas_number' => '123-45-6',
                'ufi_number' => 'TEST-UFI',
                'hazard_pictograms' => json_encode([
                    'GHS07',
                ]),
                'h_statements' => json_encode([
                    'H315',
                ]),
                'p_statements' => json_encode([
                    'P280',
                ]),
                'usage_location' => 'Stara lokacija',
                'annual_quantity' => '100',
                'gvi_kgvi' => 'TEST GVI',
                'voc' => 'TEST VOC',
                'stl_hzjz' => '2025-01-01',
                'attachments' => json_encode([
                    'chemicals/test-stl.pdf',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => null,
            ], $overrides)
        );

        return Chemical::withTrashed()
            ->findOrFail($id);
    }

    private function row(
        array $overrides = []
    ): array {
        return array_replace([
            'name' => 'Test kemikalija A',
            'cas' => '123-45-6',
            'ufi' => null,
            'pictograms' => null,
            'h' => null,
            'p' => null,
            'location' => 'Hala 1',
            'quantity' => null,
            'gvi' => null,
            'voc' => null,
            'date' => null,
        ], $overrides);
    }

    private function workbook(
        array $rows,
        ?array $headers = null
    ): string {
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setCellValue(
            'A1',
            'Predložak za uvoz kemikalija'
        );

        $sheet->setCellValue(
            'A2',
            'ZNR LIDER'
        );

        $sheet->setCellValue(
            'A3',
            'Podaci od petog retka'
        );

        $sheet->fromArray(
            $headers ?? self::HEADERS,
            null,
            'A4'
        );

        foreach ($rows as $index => $row) {
            $values = [
                $row['name'],
                $row['cas'],
                $row['ufi'],
                $row['pictograms'],
                $row['h'],
                $row['p'],
                $row['location'],
                $row['quantity'],
                $row['gvi'],
                $row['voc'],
                $row['date'],
            ];

            foreach ($values as $column => $value) {
                if ($value === null) {
                    continue;
                }

                $coordinate = [
                    $column + 1,
                    $index + 5,
                ];

                if (is_string($value)) {
                    $sheet->setCellValueExplicit(
                        $coordinate,
                        $value,
                        DataType::TYPE_STRING
                    );
                } else {
                    $sheet->setCellValue(
                        $coordinate,
                        $value
                    );
                }
            }
        }

        Storage::disk('local')
            ->makeDirectory('imports');

        $path = Storage::disk('local')->path(
            'imports/'
                . Str::uuid()
                . '.xlsx'
        );

        (new Xlsx($spreadsheet))->save($path);

        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function confirm(
        string $path,
        string $mode = 'new_only'
    ): array {
        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        return $this->service->confirm(
            'chemicals',
            $path,
            $token,
            $mode
        );
    }

    private function assertImportForbidden(
        callable $callback
    ): void {
        try {
            $callback();

            $this->fail(
                'Expected HTTP 403.'
            );
        } catch (HttpException $exception) {
            $this->assertSame(
                403,
                $exception->getStatusCode()
            );
        }
    }

    public function test_preview_does_not_write_to_database_or_activity_log(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $result = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );

        $this->assertDatabaseCount(
            'activity_logs',
            0
        );
    }

    public function test_new_import_preserves_owner_and_data(): void
    {
        $path = $this->workbook([
            $this->row([
                'ufi' => 'TEST-UFI',
                'location' => 'Skladište',
                'quantity' => '125,50',
                'gvi' => 'TEST GVI',
                'voc' => 'TEST VOC',
                'date' => '18.12.2026.',
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertDatabaseHas(
            'chemicals',
            [
                'user_id' => 1,
                'product_name' => 'Test kemikalija A',
                'cas_number' => '123-45-6',
                'ufi_number' => 'TEST-UFI',
                'usage_location' => 'Skladište',
                'annual_quantity' => '125,50',
                'gvi_kgvi' => 'TEST GVI',
                'voc' => 'TEST VOC',
            ]
        );

        $chemical = Chemical::query()
            ->where('user_id', 1)
            ->where(
                'product_name',
                'Test kemikalija A'
            )
            ->firstOrFail();

        $this->assertSame(
            '2026-12-18',
            $chemical->stl_hzjz?->format(
                'Y-m-d'
            )
        );
    }

    public function test_repeated_import_does_not_create_duplicates(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $repeat = $this->confirm($path);

        $this->assertSame(0, $repeat['created']);
        $this->assertSame(1, $repeat['unchanged']);

        $this->assertDatabaseCount(
            'chemicals',
            1
        );
    }

    public function test_duplicate_rows_are_detected_using_normalized_cas(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'TEST KEMIKALIJA A',
                'cas' => '123- 45-6',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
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

        $duplicates = collect(
            $preview->rows()
        )->where('status', 'duplicate');

        $this->assertSame(
            6,
            $duplicates->first()['row']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            1
        );
    }

    public function test_same_name_with_different_cas_is_not_duplicate(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'cas' => '999-99-9',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            2
        );
    }

    public function test_empty_cas_is_supported_and_repeat_is_safe(): void
    {
        $path = $this->workbook([
            $this->row([
                'cas' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['unchanged']
        );

        $this->assertDatabaseCount(
            'chemicals',
            1
        );

        $this->assertDatabaseHas(
            'chemicals',
            [
                'cas_number' => null,
            ]
        );
    }

    public function test_missing_required_fields_are_reported_with_row_numbers(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => null,
            ]),

            $this->row([
                'location' => null,
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            2,
            $preview->summary()['errors']
        );

        $this->assertSame(
            [5, 6],
            collect(
                $preview->rows()
            )->pluck('row')->all()
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_missing_product_name_header_blocks_import(): void
    {
        $headers = self::HEADERS;

        $headers[0] = 'Nepoznati stupac';

        $path = $this->workbook(
            [$this->row()],
            $headers
        );

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->expectException(
            DomainException::class
        );

        $this->confirm($path);
    }

    public function test_duplicate_header_alias_is_a_file_error(): void
    {
        $headers = self::HEADERS;

        $headers[2] = 'CAS';

        $path = $this->workbook(
            [$this->row()],
            $headers
        );

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_database_length_limits_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => str_repeat('A', 192),
            ]),

            $this->row([
                'cas' => str_repeat('B', 192),
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            2,
            $preview->summary()['errors']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_invalid_text_and_impossible_calendar_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'date' => 'neispravan datum',
            ]),

            $this->row([
                'date' => '31.02.2026.',
            ]),

            $this->row([
                'date' => '29.02.2025.',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            3,
            $preview->summary()['errors']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_numeric_excel_date_and_valid_leap_date_are_preserved(): void
    {
        $serial = Date::PHPToExcel(
            new DateTimeImmutable(
                '2028-02-29'
            )
        );

        $path = $this->workbook([
            $this->row([
                'date' => $serial,
            ]),

            $this->row([
                'name' => 'Test kemikalija B',
                'date' => '28.02.2029.',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->confirm($path)['created']
        );

        $chemicalA = Chemical::query()
            ->where('user_id', 1)
            ->where(
                'product_name',
                'Test kemikalija A'
            )
            ->firstOrFail();

        $chemicalB = Chemical::query()
            ->where('user_id', 1)
            ->where(
                'product_name',
                'Test kemikalija B'
            )
            ->firstOrFail();

        $this->assertSame(
            '2028-02-29',
            $chemicalA->stl_hzjz?->format(
                'Y-m-d'
            )
        );

        $this->assertSame(
            '2029-02-28',
            $chemicalB->stl_hzjz?->format(
                'Y-m-d'
            )
        );
    }

    public function test_two_digit_year_is_interpreted_correctly(): void
    {
        $path = $this->workbook([
            $this->row([
                'date' => '18.12.26.',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $chemical = Chemical::query()
            ->where('user_id', 1)
            ->where(
                'product_name',
                'Test kemikalija A'
            )
            ->firstOrFail();

        $this->assertSame(
            '2026-12-18',
            $chemical->stl_hzjz?->format(
                'Y-m-d'
            )
        );
    }
    public function test_existing_pictogram_and_statement_normalization_is_preserved(): void
    {
        $path = $this->workbook([
            $this->row([
                'pictograms' => 'GHS1; GHS02.png; GHS1',
                'h' => 'H315; H315',
                'p' => 'P280e',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $chemical = Chemical::query()->firstOrFail();

        $this->assertSame(
            [
                'GHS01',
                'GHS02',
            ],
            $chemical->hazard_pictograms
        );

        $this->assertSame(
            ['H315'],
            $chemical->h_statements
        );

        $this->assertSame(
            ['P280'],
            $chemical->p_statements
        );
    }

    public function test_unknown_codes_and_partial_invalid_combinations_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'pictograms' => 'GHS07; GHS99',
            ]),

            $this->row([
                'h' => 'H999',
            ]),

            $this->row([
                'p' => 'P305+P999',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            3,
            $preview->summary()['errors']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_new_only_does_not_update_existing_record(): void
    {
        $chemical = $this->chemical();

        $path = $this->workbook([
            $this->row([
                'location' => 'Nova lokacija',
            ]),
        ]);

        $result = $this->confirm(
            $path,
            'new_only'
        );

        $this->assertSame(
            0,
            $result['updated']
        );

        $this->assertSame(
            1,
            $result['skipped']
        );

        $this->assertSame(
            'Stara lokacija',
            $chemical->fresh()->usage_location
        );
    }

    public function test_update_preserves_empty_cells_attachments_and_identity(): void
    {
        $chemical = $this->chemical();

        $path = $this->workbook([
            $this->row([
                'name' => 'TEST KEMIKALIJA A',
                'cas' => '123- 45-6',
                'ufi' => '/',
                'location' => 'Nova lokacija',
            ]),
        ]);

        $result = $this->confirm(
            $path,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $result['updated']
        );

        $fresh = $chemical->fresh();

        $this->assertSame(
            'Test kemikalija A',
            $fresh->product_name
        );

        $this->assertSame(
            '123-45-6',
            $fresh->cas_number
        );

        $this->assertSame(
            'TEST-UFI',
            $fresh->ufi_number
        );

        $this->assertSame(
            'Nova lokacija',
            $fresh->usage_location
        );

        $this->assertSame(
            '100',
            $fresh->annual_quantity
        );

        $this->assertSame(
            ['GHS07'],
            $fresh->hazard_pictograms
        );

        $this->assertSame(
            ['H315'],
            $fresh->h_statements
        );

        $this->assertSame(
            ['P280'],
            $fresh->p_statements
        );

        $this->assertSame(
            '2025-01-01',
            $fresh->stl_hzjz->format('Y-m-d')
        );

        $this->assertSame(
            ['chemicals/test-stl.pdf'],
            $fresh->attachments
        );

        $this->assertDatabaseCount(
            'chemicals',
            1
        );
    }

    public function test_archived_record_is_not_updated_restored_or_duplicated(): void
    {
        $chemical = $this->chemical([
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row(),
        ]);

        $result = $this->confirm(
            $path,
            'new_and_update'
        );

        $this->assertSame(
            0,
            $result['created']
        );

        $this->assertSame(
            0,
            $result['updated']
        );

        $this->assertSame(
            1,
            $result['skipped']
        );

        $this->assertTrue(
            Chemical::withTrashed()
                ->findOrFail($chemical->id)
                ->trashed()
        );

        $this->assertDatabaseCount(
            'chemicals',
            1
        );
    }

    public function test_active_record_has_priority_over_archived_duplicate(): void
    {
        $archived = $this->chemical([
            'deleted_at' => now(),
        ]);

        $active = $this->chemical([
            'usage_location' => 'Aktivna lokacija',
        ]);

        $path = $this->workbook([
            $this->row([
                'location' => 'Nova lokacija',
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
            'Nova lokacija',
            $active->fresh()->usage_location
        );

        $this->assertTrue(
            Chemical::withTrashed()
                ->findOrFail($archived->id)
                ->trashed()
        );

        $this->assertDatabaseCount(
            'chemicals',
            2
        );
    }

    public function test_ambiguous_active_identity_is_not_updated(): void
    {
        $first = $this->chemical();

        $second = $this->chemical();

        $path = $this->workbook([
            $this->row([
                'location' => 'Nova lokacija',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['errors']
        );

        $this->assertSame(
            0,
            $this->confirm(
                $path,
                'new_and_update'
            )['updated']
        );

        $this->assertSame(
            'Stara lokacija',
            $first->fresh()->usage_location
        );

        $this->assertSame(
            'Stara lokacija',
            $second->fresh()->usage_location
        );
    }

    public function test_other_organization_records_are_never_matched_or_updated(): void
    {
        $other = $this->chemical([
            'user_id' => 2,
        ]);

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseHas(
            'chemicals',
            [
                'user_id' => 1,
                'product_name' => 'Test kemikalija A',
            ]
        );

        $this->assertSame(
            'Stara lokacija',
            $other->fresh()->usage_location
        );

        $this->assertDatabaseCount(
            'chemicals',
            2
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
                    'chemicals' => [
                        'view',
                        'create',
                        'update',
                    ],
                ]
            )
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseHas(
            'chemicals',
            [
                'user_id' => 1,
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'module' => 'Kemikalije',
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

        Auth::setUser(
            $this->createUser(
                3,
                'org_user',
                1,
                [
                    'chemicals' => [
                        'view',
                        'create',
                    ],
                ]
            )
        );

        $this->assertImportForbidden(
            fn () => $this->service->prepare(
                'chemicals',
                $path
            )
        );

        Auth::setUser(
            $this->createUser(
                4,
                'org_user',
                1,
                [
                    'chemicals' => [
                        'view',
                        'update',
                    ],
                ]
            )
        );

        $this->assertImportForbidden(
            fn () => $this->service->prepare(
                'chemicals',
                $path
            )
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_disabled_module_cannot_be_imported_even_by_owner(): void
    {
        Auth::setUser(
            $this->createUser(
                3,
                'org_admin',
                null,
                null,
                []
            )
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->assertImportForbidden(
            fn () => $this->service->prepare(
                'chemicals',
                $path
            )
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_revoked_update_permission_blocks_confirmation(): void
    {
        $user = $this->createUser(
            3,
            'org_user',
            1,
            [
                'chemicals' => [
                    'view',
                    'create',
                    'update',
                ],
            ]
        );

        Auth::setUser($user);

        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        DB::table('users')
            ->where('id', 3)
            ->update([
                'module_permissions' => json_encode([
                    'chemicals' => [
                        'view',
                        'create',
                    ],
                ]),
            ]);

        Auth::setUser(
            User::query()->findOrFail(3)
        );

        $this->assertImportForbidden(
            fn () => $this->service->confirm(
                'chemicals',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_changed_database_record_invalidates_preview(): void
    {
        $chemical = $this->chemical();

        $path = $this->workbook([
            $this->row([
                'location' => 'Excel lokacija',
            ]),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        DB::table('chemicals')
            ->where('id', $chemical->id)
            ->update([
                'usage_location' => 'Ručna promjena',
            ]);

        try {
            $this->service->confirm(
                'chemicals',
                $path,
                $token,
                'new_and_update'
            );

            $this->fail(
                'Expected stale preview rejection.'
            );
        } catch (DomainException $exception) {
            $this->assertStringContainsString(
                'promijenjeni',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            'Ručna promjena',
            $chemical->fresh()->usage_location
        );
    }

    public function test_changed_file_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        $otherPath = $this->workbook([
            $this->row([
                'location' => 'Druga lokacija',
            ]),
        ]);

        $this->expectException(
            DomainException::class
        );

        $this->service->confirm(
            'chemicals',
            $otherPath,
            $token,
            'new_only'
        );
    }

    public function test_preview_token_is_bound_to_actor_and_owner(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        Auth::setUser(
            User::query()->findOrFail(2)
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'chemicals'
            )
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->confirm(
            'chemicals',
            $path,
            $token,
            'new_only'
        );
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        $this->travel(16)->minutes();

        try {
            $this->service->confirm(
                'chemicals',
                $path,
                $token,
                'new_only'
            );

            $this->fail(
                'Expected expired preview rejection.'
            );
        } catch (DomainException) {
            $this->assertDatabaseCount(
                'chemicals',
                0
            );
        } finally {
            $this->travelBack();
        }
    }

    public function test_failed_insert_rolls_back_records_and_activity_logs(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row([
                'name' => 'Blokirana kemikalija',
            ]),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        DB::unprepared(
            "
            CREATE TRIGGER reject_test_chemical
            BEFORE INSERT ON chemicals
            WHEN NEW.product_name = 'Blokirana kemikalija'
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Forced chemical insert failure'
                );
            END
            "
        );

        try {
            $this->service->confirm(
                'chemicals',
                $path,
                $token,
                'new_only'
            );

            $this->fail(
                'Expected database failure.'
            );
        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'Forced chemical insert failure',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'chemicals',
            0
        );

        $this->assertDatabaseCount(
            'activity_logs',
            0
        );
    }

    public function test_import_is_logged_once_and_token_is_consumed(): void
    {
        $path = $this->workbook([
            $this->row(),

            $this->row(),

            $this->row([
                'name' => null,
            ]),
        ]);

        $token = $this->service->prepare(
            'chemicals',
            $path
        );

        $result = $this->service->confirm(
            'chemicals',
            $path,
            $token,
            'new_only'
        );

        $this->assertSame(
            [
                'created' => 1,
                'updated' => 0,
                'unchanged' => 0,
                'skipped' => 2,
            ],
            $result
        );

        $logs = ActivityLog::query()
            ->where('module', 'Kemikalije')
            ->where('action', 'import')
            ->get();

        $this->assertCount(
            1,
            $logs
        );

        $this->assertStringContainsString(
            'Dodano: 1.',
            $logs->first()->description
        );

        $this->assertStringContainsString(
            'Preskočeno: 2.',
            $logs->first()->description
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'chemicals'
            )
        );

        $this->expectException(
            DomainException::class
        );

        $this->service->confirm(
            'chemicals',
            $path,
            $token,
            'new_only'
        );
    }

    public function test_original_direct_import_remains_compatible(): void
    {
        $path = $this->workbook([
            $this->row([
                'date' => '18.12.2026.',
                'pictograms' => 'GHS07',
            ]),
        ]);

        $import = new ChemicalsImport();

        Excel::import(
            $import,
            $path
        );

        $this->assertSame(
            1,
            $import->created
        );

        $this->assertDatabaseHas(
            'chemicals',
            [
                'user_id' => 1,
                'product_name' => 'Test kemikalija A',
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'module' => 'Kemikalije',
                'action' => 'import',
            ]
        );
    }

    public function test_excel_statement_separators_are_normalized_without_losing_codes(): void
    {
        $path = $this->workbook([
            $this->row([
                'h' => 'H336 EUH066',
                'p' => "P381, P403\n+ P235, "
                    . 'P305+P351,+P338',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            0,
            $preview->summary()['errors']
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $chemical = Chemical::query()->firstOrFail();

        $this->assertSame(
            [
                'H336',
                'EUH066',
            ],
            $chemical->h_statements
        );

        $this->assertSame(
            [
                'P381',
                'P403+P235',
                'P305+P351+P338',
            ],
            $chemical->p_statements
        );
    }

    public function test_unknown_codes_remain_errors_after_separator_normalization(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => 'Kemikalija 1',
                'h' => 'H336 EU066',
            ]),

            $this->row([
                'name' => 'Kemikalija 2',
                'p' => 'P305+P351,+P999',
            ]),

            $this->row([
                'name' => 'Kemikalija 3',
                'p' => 'P241.1',
            ]),

            $this->row([
                'name' => 'Kemikalija 4',
                'p' => 'P210; EUH208',
            ]),

            $this->row([
                'name' => 'Kemikalija 5',
                'p' => 'P403++P235',
            ]),
        ]);

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            5,
            $preview->summary()['errors']
        );

        $this->assertSame(
            0,
            $preview->summary()['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_recognized_ghs_legend_sheet_does_not_block_import(): void
    {
        $path = $this->workbook([
            $this->row([
                'pictograms' => 'GHS02; GHS07',
            ]),
        ]);

        $spreadsheet =
            \PhpOffice\PhpSpreadsheet\IOFactory::load(
                $path
            );

        try {
            $legend = $spreadsheet->createSheet();

            $legend->setTitle('Oznake');

            $legend->fromArray(
                [
                    'Piktogram',
                    'Šifra',
                    'Značenje',
                ],
                null,
                'A1'
            );

            for ($index = 1; $index <= 9; $index++) {
                $legend->setCellValue(
                    'B' . ($index + 1),
                    sprintf(
                        'GHS%02d',
                        $index
                    )
                );

                $legend->setCellValue(
                    'C' . ($index + 1),
                    'Opis piktograma'
                );
            }

            (new Xlsx($spreadsheet))->save(
                $path
            );
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            0,
            $preview->summary()['file_errors']
        );

        $this->assertSame(
            0,
            $preview->summary()['errors']
        );

        $this->assertSame(
            1,
            $preview->summary()['total']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            1
        );
    }

    public function test_invalid_sheet_named_oznake_is_not_silently_ignored(): void
    {
        $path = $this->workbook([
            $this->row(),
        ]);

        $spreadsheet =
            \PhpOffice\PhpSpreadsheet\IOFactory::load(
                $path
            );

        try {
            $sheet = $spreadsheet->createSheet();

            $sheet->setTitle('Oznake');

            $sheet->setCellValue(
                'A1',
                'Nepoznati sadržaj'
            );

            $sheet->setCellValue(
                'A4',
                'Neispravno zaglavlje'
            );

            (new Xlsx($spreadsheet))->save(
                $path
            );
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->expectException(
            DomainException::class
        );

        $this->confirm($path);
    }

    public function test_embedded_pictogram_without_ghs_code_is_rejected(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => 'Kemikalija sa slikom',
                'pictograms' => null,
            ]),
        ]);

        $imagePath = Storage::disk('local')->path(
            'imports/'
                . Str::uuid()
                . '.png'
        );

        file_put_contents(
            $imagePath,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGP8//8/AymAiSTVoxpGNQwpDQBVbQMdPVIhQwAAAABJRU5ErkJggg==',
                true
            )
        );

        $spreadsheet =
            \PhpOffice\PhpSpreadsheet\IOFactory::load(
                $path
            );

        try {
            $drawing =
                new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();

            $drawing->setName(
                'Test piktogram'
            );

            $drawing->setPath($imagePath);

            $drawing->setCoordinates('D5');

            $drawing->setWorksheet(
                $spreadsheet->getActiveSheet()
            );

            (new Xlsx($spreadsheet))->save(
                $path
            );
        } finally {
            $spreadsheet->disconnectWorksheets();

            if (is_file($imagePath)) {
                unlink($imagePath);
            }
        }

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['errors']
        );

        $this->assertSame(
            0,
            $preview->summary()['created']
        );

        $this->assertDatabaseCount(
            'chemicals',
            0
        );
    }

    public function test_embedded_pictogram_with_textual_ghs_code_can_be_imported(): void
    {
        $path = $this->workbook([
            $this->row([
                'pictograms' => 'GHS07',
            ]),
        ]);

        $imagePath = Storage::disk('local')->path(
            'imports/'
                . Str::uuid()
                . '.png'
        );

        file_put_contents(
            $imagePath,
            base64_decode(
                'iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGP8//8/AymAiSTVoxpGNQwpDQBVbQMdPVIhQwAAAABJRU5ErkJggg==',
                true
            )
        );

        $spreadsheet =
            \PhpOffice\PhpSpreadsheet\IOFactory::load(
                $path
            );

        try {
            $drawing =
                new \PhpOffice\PhpSpreadsheet\Worksheet\Drawing();

            $drawing->setName(
                'Test piktogram'
            );

            $drawing->setPath($imagePath);

            $drawing->setCoordinates('D5');

            $drawing->setWorksheet(
                $spreadsheet->getActiveSheet()
            );

            (new Xlsx($spreadsheet))->save(
                $path
            );
        } finally {
            $spreadsheet->disconnectWorksheets();

            if (is_file($imagePath)) {
                unlink($imagePath);
            }
        }

        $preview = $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            0,
            $preview->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $chemical = Chemical::query()->firstOrFail();

        $this->assertSame(
            ['GHS07'],
            $chemical->hazard_pictograms
        );
    }

    public function test_chemical_preview_restores_excel_reader_configuration(): void
    {
        $original = config(
            'excel.imports.read_only',
            true
        );

        $path = $this->workbook([
            $this->row(),
        ]);

        $this->service->preview(
            'chemicals',
            $path
        );

        $this->assertSame(
            $original,
            config('excel.imports.read_only')
        );
    }
}