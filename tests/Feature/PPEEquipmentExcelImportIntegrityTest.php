<?php

namespace Tests\Feature;

use App\Imports\PPEEquipmentImport;
use App\Models\ActivityLog;
use App\Models\PPEEquipment;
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
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class PPEEquipmentExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private User $owner;

    private array $files = [];

    /*
    |--------------------------------------------------------------------------
    | ISOLATED TEST ENVIRONMENT
    |--------------------------------------------------------------------------
    */

    protected function setUp(): void
    {
        parent::setUp();

        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(
                config('database.connections.sqlite.url')
            )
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

        $this->createSupportingTables();

        $this->owner = $this->createUser(
            1,
            'org_admin'
        );

        $this->createUser(
            2,
            'org_admin'
        );

        Auth::setUser($this->owner);

        $this->service = app(
            ExcelImportService::class
        );
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | DATABASE TABLES
    |--------------------------------------------------------------------------
    */

    private function createSupportingTables(): void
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

                $table->unsignedBigInteger(
                    'parent_user_id'
                )->nullable();

                $table->boolean(
                    'can_manage_subusers'
                )->default(false);

                $table->json('quick_actions')->nullable();
                $table->json('module_permissions')->nullable();

                $table->unsignedBigInteger(
                    'storage_quota_mb'
                )->nullable();

                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'activity_logs',
            function (Blueprint $table): void {
                $table->id();

                $table->unsignedBigInteger(
                    'user_id'
                )->nullable();

                $table->unsignedBigInteger(
                    'owner_id'
                )->nullable();

                $table->string('module')->nullable();
                $table->string('action')->nullable();
                $table->string('record_type')->nullable();

                $table->unsignedBigInteger(
                    'record_id'
                )->nullable();

                $table->string('title')->nullable();
                $table->text('description')->nullable();
                $table->text('url')->nullable();
                $table->string('ip_address')->nullable();

                $table->timestamps();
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

                $table->string(
                    'standard',
                    255
                )->nullable();

                $table->unsignedInteger(
                    'duration_months'
                )->nullable();

                $table->boolean(
                    'is_active'
                )->default(true);

                $table->json(
                    'attachments'
                )->nullable();

                $table->timestamps();

                $table->unique(
                    [
                        'user_id',
                        'name',
                    ],
                    'ppe_equipments_user_id_name_unique'
                );
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TEST DATA AND HELPERS
    |--------------------------------------------------------------------------
    */

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null,
        array $modules = [
            'ppe_logs',
            'machines',
        ]
    ): User {
        DB::table('users')->insert([
            'id' => $id,
            'name' => 'Test user ' . $id,
            'email' => "test{$id}@example.test",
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
            'module_permissions' => $permissions === null
                ? null
                : json_encode($permissions),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function defaultRow(
        array $overrides = []
    ): array {
        return array_replace([
            'Naziv OZO' => 'Test zaštitne rukavice',
            'HRN EN / Norma' => 'TEST NORMA',
            'Rok uporabe (mjeseci)' => 12,
        ], $overrides);
    }

    private function workbook(
        array $rows,
        ?array $headers = null
    ): string {
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setTitle('Registar OZO');

        if ($headers === null) {
            $headers = [];

            foreach ($rows as $row) {
                $headers = array_values(
                    array_unique(
                        array_merge(
                            $headers,
                            array_keys($row)
                        )
                    )
                );
            }
        }

        /*
         * Registar OZO ima zaglavlje u prvom
         * retku, a podatke od drugog retka.
         */
        foreach (
            $headers as $index => $header
        ) {
            $column = Coordinate::stringFromColumnIndex(
                $index + 1
            );

            $sheet->setCellValueExplicit(
                $column . '1',
                $header,
                DataType::TYPE_STRING
            );
        }

        foreach (
            $rows as $rowIndex => $row
        ) {
            foreach (
                $headers as $index => $header
            ) {
                $value = $row[$header] ?? null;

                if ($value === null) {
                    continue;
                }

                $column = Coordinate::stringFromColumnIndex(
                    $index + 1
                );

                $coordinate =
                    $column . ($rowIndex + 2);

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

        $path = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'znr-ppe-equipment-import-'
            . Str::uuid()
            . '.xlsx';

        $this->files[] = $path;

        (new Xlsx($spreadsheet))->save($path);

        $spreadsheet->disconnectWorksheets();

        return $path;
    }

    private function confirm(
        string $path,
        string $mode = 'new_and_update'
    ): array {
        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        return $this->service->confirm(
            'ppe_equipment',
            $path,
            $token,
            $mode
        );
    }

    private function importLogCount(): int
    {
        return ActivityLog::query()
            ->where('module', 'Registar OZO')
            ->where('action', 'import')
            ->count();
    }

    private function assertDomainRejected(
        callable $callback
    ): void {
        try {
            $callback();

            $this->fail(
                'Expected a DomainException.'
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
                'Expected HTTP 403.'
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
    | PREVIEW AND NORMAL IMPORT
    |--------------------------------------------------------------------------
    */

    public function test_preview_does_not_create_equipment_or_activity_logs(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );

        $this->assertDatabaseCount(
            'activity_logs',
            0
        );
    }

    public function test_new_import_preserves_owner_name_standard_and_duration(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'user_id' => 1,
                'name' => 'Test zaštitne rukavice',
                'standard' => 'TEST NORMA',
                'duration_months' => 12,
                'is_active' => true,
            ]
        );
    }

    public function test_repeat_does_not_create_duplicates(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $result = $this->confirm($path);

        $this->assertSame(
            0,
            $result['created']
        );

        $this->assertSame(
            1,
            $result['unchanged']
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_optional_standard_and_duration_can_be_empty(): void
    {
        $path = $this->workbook([
            [
                'Naziv OZO' => 'Test OZO samo naziv',
            ],
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $equipment = PPEEquipment::query()
            ->firstOrFail();

        $this->assertNull(
            $equipment->standard
        );

        $this->assertNull(
            $equipment->duration_months
        );

        $this->assertTrue(
            $equipment->is_active
        );
    }

    public function test_existing_header_aliases_remain_supported(): void
    {
        $path = $this->workbook([
            [
                'Name' => 'Test OZO alias',
                'Standard' => 'TEST ALIAS',
                'Duration months' => 24,
            ],
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'user_id' => 1,
                'name' => 'Test OZO alias',
                'standard' => 'TEST ALIAS',
                'duration_months' => 24,
            ]
        );
    }

    /*
    |--------------------------------------------------------------------------
    | HEADER AND ROW VALIDATION
    |--------------------------------------------------------------------------
    */

    public function test_missing_required_header_blocks_confirmation(): void
    {
        $path = $this->workbook([
            [
                'Norma' => 'TEST NORMA',
                'Rok uporabe' => 12,
            ],
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->assertSame(
            1,
            $preview->rows()[0]['row']
        );

        $this->assertDomainRejected(
            fn () => $this->confirm($path)
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_duplicate_header_alias_blocks_confirmation(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv' => 'Drugi naziv',
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['file_errors']
        );

        $this->assertDomainRejected(
            fn () => $this->confirm($path)
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_missing_name_reports_exact_excel_row(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv OZO' => null,
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['errors']
        );

        $this->assertSame(
            2,
            $preview->rows()[0]['row']
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_blank_excel_rows_are_ignored(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
            $this->defaultRow([
                'Naziv OZO' => null,
                'HRN EN / Norma' => null,
                'Rok uporabe (mjeseci)' => null,
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test zaštitna obuća',
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            2,
            $preview->summary()['total']
        );

        $this->assertSame(
            2,
            $preview->summary()['created']
        );

        $this->assertSame(
            4,
            $preview->rows()[1]['row']
        );
    }

    public function test_name_and_standard_length_limits_are_rejected(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv OZO' => str_repeat(
                    'A',
                    192
                ),
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test OZO B',
                'HRN EN / Norma' => str_repeat(
                    'B',
                    192
                ),
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            2,
            $preview->summary()['errors']
        );

        $this->assertSame(
            0,
            $preview->summary()['created']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DURATION VALIDATION
    |--------------------------------------------------------------------------
    */

    public function test_zero_and_maximum_duration_are_allowed(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv OZO' => 'Test OZO nula',
                'Rok uporabe (mjeseci)' => 0,
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test OZO maksimum',
                'Rok uporabe (mjeseci)' => 120,
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            2,
            $result['created']
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'name' => 'Test OZO nula',
                'duration_months' => 0,
            ]
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'name' => 'Test OZO maksimum',
                'duration_months' => 120,
            ]
        );
    }

    public function test_invalid_text_negative_excessive_and_fractional_durations_are_rejected(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv OZO' => 'Test A',
                'Rok uporabe (mjeseci)' => -1,
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test B',
                'Rok uporabe (mjeseci)' => 121,
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test C',
                'Rok uporabe (mjeseci)' => 'nije broj',
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test D',
                'Rok uporabe (mjeseci)' => 2.5,
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Test E',
                'Rok uporabe (mjeseci)' => 120.5,
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            5,
            $preview->summary()['errors']
        );

        $result = $this->confirm($path);

        $this->assertSame(
            5,
            $result['skipped']
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | DUPLICATES AND CORRECTED FILES
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_name_is_detected_even_when_standard_is_different(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
            $this->defaultRow([
                'HRN EN / Norma' => 'DRUGA NORMA',
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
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
            3,
            $preview->rows()[1]['row']
        );

        $this->confirm($path);

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );

        $this->assertSame(
            'TEST NORMA',
            PPEEquipment::query()
                ->firstOrFail()
                ->standard
        );
    }

    public function test_case_whitespace_and_diacritic_variations_are_detected_as_duplicates_in_excel(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Naziv OZO' => 'Zaštitne rukavice',
            ]),
            $this->defaultRow([
                'Naziv OZO' => '  ZAŠTITNE   RUKAVICE  ',
            ]),
            $this->defaultRow([
                'Naziv OZO' => 'Zastitne rukavice',
            ]),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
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
    }

    public function test_invalid_row_does_not_reserve_identity_of_following_valid_row(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Rok uporabe (mjeseci)' => 121,
            ]),
            $this->defaultRow(),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['errors']
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $this->assertSame(
            0,
            $preview->summary()['duplicates']
        );

        $this->confirm($path);

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_corrected_file_imports_only_missing_records(): void
    {
        $valid = $this->defaultRow();

        $invalid = $this->defaultRow([
            'Naziv OZO' => 'Test zaštitna obuća',
            'Rok uporabe (mjeseci)' => -1,
        ]);

        $first = $this->workbook([
            $valid,
            $invalid,
        ]);

        $this->assertSame(
            1,
            $this->confirm($first)['created']
        );

        $invalid['Rok uporabe (mjeseci)'] = 24;

        $second = $this->workbook([
            $valid,
            $invalid,
        ]);

        $result = $this->confirm($second);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertSame(
            1,
            $result['unchanged']
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            2
        );
    }

    /*
    |--------------------------------------------------------------------------
    | UPDATE AND INACTIVE EQUIPMENT
    |--------------------------------------------------------------------------
    */

    public function test_new_only_does_not_update_existing_equipment(): void
    {
        $first = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($first);

        $second = $this->workbook([
            $this->defaultRow([
                'HRN EN / Norma' => 'NOVA NORMA',
                'Rok uporabe (mjeseci)' => 36,
            ]),
        ]);

        $result = $this->confirm(
            $second,
            'new_only'
        );

        $this->assertSame(
            1,
            $result['skipped']
        );

        $this->assertSame(
            0,
            $result['updated']
        );

        $equipment = PPEEquipment::query()
            ->firstOrFail();

        $this->assertSame(
            'TEST NORMA',
            $equipment->standard
        );

        $this->assertSame(
            12,
            $equipment->duration_months
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_update_preserves_identity_and_changes_standard_and_duration(): void
    {
        $this->confirm(
            $this->workbook([
                $this->defaultRow(),
            ])
        );

        $equipment = PPEEquipment::query()
            ->firstOrFail();

        $originalId = $equipment->getKey();

        $path = $this->workbook([
            $this->defaultRow([
                'HRN EN / Norma' => 'NOVA NORMA',
                'Rok uporabe (mjeseci)' => 36,
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['updated']
        );

        $equipment->refresh();

        $this->assertSame(
            $originalId,
            $equipment->getKey()
        );

        $this->assertSame(
            1,
            (int) $equipment->user_id
        );

        $this->assertSame(
            'NOVA NORMA',
            $equipment->standard
        );

        $this->assertSame(
            36,
            $equipment->duration_months
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_empty_optional_cells_do_not_delete_existing_values(): void
    {
        $this->confirm(
            $this->workbook([
                $this->defaultRow(),
            ])
        );

        $path = $this->workbook([
            $this->defaultRow([
                'HRN EN / Norma' => null,
                'Rok uporabe (mjeseci)' => null,
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['unchanged']
        );

        $equipment = PPEEquipment::query()
            ->firstOrFail();

        $this->assertSame(
            'TEST NORMA',
            $equipment->standard
        );

        $this->assertSame(
            12,
            $equipment->duration_months
        );
    }

    public function test_zero_duration_can_update_existing_duration(): void
    {
        $this->confirm(
            $this->workbook([
                $this->defaultRow(),
            ])
        );

        $path = $this->workbook([
            $this->defaultRow([
                'Rok uporabe (mjeseci)' => 0,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['updated']
        );

        $this->assertSame(
            0,
            PPEEquipment::query()
                ->firstOrFail()
                ->duration_months
        );
    }

    public function test_inactive_equipment_is_not_reactivated_or_duplicated(): void
    {
        $equipment = PPEEquipment::create([
            'user_id' => 1,
            'name' => 'Test zaštitne rukavice',
            'standard' => 'STARA NORMA',
            'duration_months' => 6,
            'is_active' => false,
        ]);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['updated']
        );

        $equipment->refresh();

        $this->assertFalse(
            $equipment->is_active
        );

        $this->assertSame(
            'TEST NORMA',
            $equipment->standard
        );

        $this->assertSame(
            12,
            $equipment->duration_months
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    public function test_excel_cannot_change_existing_equipment_owner_status_or_attachments(): void
    {
        $attachment =
            'ppe-equipment/1/attachments/existing.pdf';

        Storage::disk('public')->put(
            $attachment,
            'TEST PDF'
        );

        $equipment = PPEEquipment::create([
            'user_id' => 1,
            'name' => 'Test zaštitne rukavice',
            'standard' => 'STARA NORMA',
            'duration_months' => 6,
            'is_active' => false,
            'attachments' => [
                $attachment,
            ],
        ]);

        $path = $this->workbook([
            $this->defaultRow([
                'user_id' => 2,
                'is_active' => 1,
                'attachments' => 'another-file.pdf',
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['updated']
        );

        $equipment->refresh();

        $this->assertSame(
            1,
            (int) $equipment->user_id
        );

        $this->assertFalse(
            $equipment->is_active
        );

        $this->assertSame(
            [$attachment],
            $equipment->attachments
        );

        Storage::disk('public')->assertExists(
            $attachment
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TENANT ISOLATION AND PERMISSIONS
    |--------------------------------------------------------------------------
    */

    public function test_other_organization_equipment_is_not_matched_or_updated(): void
    {
        $foreignOwner = User::query()
            ->findOrFail(2);

        Auth::setUser($foreignOwner);

        try {
            $foreignEquipment = PPEEquipment::create([
                'user_id' => 2,
                'name' => 'Test zaštitne rukavice',
                'standard' => 'DRUGA ORGANIZACIJA',
                'duration_months' => 60,
                'is_active' => false,
            ]);

            $this->assertSame(
                2,
                (int) $foreignEquipment->fresh()->user_id
            );
        } finally {
            Auth::setUser($this->owner);
        }

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $preview = $this->service->preview(
            'ppe_equipment',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $foreignEquipment->refresh();

        $this->assertSame(
            'DRUGA ORGANIZACIJA',
            $foreignEquipment->standard
        );

        $this->assertSame(
            60,
            $foreignEquipment->duration_months
        );

        $this->assertFalse(
            $foreignEquipment->is_active
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'user_id' => 1,
                'name' => 'Test zaštitne rukavice',
                'standard' => 'TEST NORMA',
                'duration_months' => 12,
            ]
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            2
        );
    }

    public function test_subuser_import_belongs_to_owner_and_logs_actual_actor(): void
    {
        $subuser = $this->createUser(
            3,
            'org_user',
            1,
            [
                'ppe_logs' => [
                    'view',
                    'create',
                    'update',
                ],
            ]
        );

        Auth::setUser($subuser);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'user_id' => 1,
                'name' => 'Test zaštitne rukavice',
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'user_id' => 3,
                'owner_id' => 1,
                'module' => 'Registar OZO',
                'action' => 'import',
            ]
        );
    }

    public function test_existing_ppe_logs_permission_key_is_used(): void
    {
        /*
         * Organizacija ima ppe_logs,
         * ali nema ppe_equipment kao ključ ovlasti.
         */
        $this->assertTrue(
            $this->owner->canAccessModule('ppe_logs')
        );

        $this->assertFalse(
            $this->owner->canAccessModule('ppe_equipment')
        );

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );
    }

    public function test_disabled_ppe_logs_module_blocks_import(): void
    {
        $user = $this->createUser(
            3,
            'org_admin',
            null,
            null,
            [
                'machines',
                'ppe_equipment',
            ]
        );

        Auth::setUser($user);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertForbidden(
            fn () => $this->service->preview(
                'ppe_equipment',
                $path
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_superadmin_cannot_import_organization_ppe_equipment(): void
    {
        $superAdmin = $this->createUser(
            3,
            'super_admin'
        );

        Auth::setUser($superAdmin);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertForbidden(
            fn () => $this->service->preview(
                'ppe_equipment',
                $path
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_revoked_module_access_blocks_confirmation(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        DB::table('users')
            ->where('id', 1)
            ->update([
                'quick_actions' => json_encode([
                    'machines',
                ]),
            ]);

        Auth::setUser(
            User::query()->findOrFail(1)
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'ppe_equipment'
            )
        );

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | STALE PREVIEW AND TOKEN INTEGRITY
    |--------------------------------------------------------------------------
    */

    public function test_changed_database_record_invalidates_preview(): void
    {
        $this->confirm(
            $this->workbook([
                $this->defaultRow(),
            ])
        );

        $path = $this->workbook([
            $this->defaultRow([
                'Rok uporabe (mjeseci)' => 36,
            ]),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        PPEEquipment::query()
            ->firstOrFail()
            ->update([
                'duration_months' => 48,
            ]);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            48,
            PPEEquipment::query()
                ->firstOrFail()
                ->duration_months
        );
    }

    public function test_changed_status_of_unchanged_equipment_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($path);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        PPEEquipment::query()
            ->firstOrFail()
            ->update([
                'is_active' => false,
            ]);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertFalse(
            PPEEquipment::query()
                ->firstOrFail()
                ->is_active
        );
    }

    public function test_record_created_after_preview_invalidates_confirmation(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        PPEEquipment::create([
            'user_id' => 1,
            'name' => 'Test zaštitne rukavice',
            'standard' => 'RUČNO KREIRANO',
            'duration_months' => 24,
            'is_active' => true,
        ]);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            1
        );

        $this->assertSame(
            'RUČNO KREIRANO',
            PPEEquipment::query()
                ->firstOrFail()
                ->standard
        );
    }

    public function test_changed_excel_file_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        $changed = $this->workbook([
            $this->defaultRow([
                'Rok uporabe (mjeseci)' => 36,
            ]),
        ]);

        copy($changed, $path);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_preview_token_cannot_be_used_by_another_user(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        Auth::setUser(
            User::query()->findOrFail(2)
        );

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    public function test_preview_token_is_independent_of_machine_import(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        $this->assertNotNull(
            $this->service->current(
                $token,
                'ppe_equipment'
            )
        );

        $this->assertNull(
            $this->service->current(
                $token,
                'machines'
            )
        );
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        $this->travel(16)->minutes();

        try {
            $this->assertDomainRejected(
                fn () => $this->service->confirm(
                    'ppe_equipment',
                    $path,
                    $token,
                    'new_and_update'
                )
            );
        } finally {
            $this->travelBack();
        }

        $this->assertDatabaseCount(
            'ppe_equipments',
            0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | TRANSACTIONAL INTEGRITY AND ACTIVITY LOG
    |--------------------------------------------------------------------------
    */

    public function test_failed_insert_rolls_back_equipment_and_activity_logs(): void
    {
        DB::unprepared("
            CREATE TRIGGER ppe_equipment_test_failure
            BEFORE INSERT ON ppe_equipments
            WHEN NEW.name = 'TEST FAILURE'
            BEGIN
                SELECT RAISE(
                    ABORT,
                    'Intentional test failure'
                );
            END;
        ");

        $path = $this->workbook([
            $this->defaultRow(),
            $this->defaultRow([
                'Naziv OZO' => 'TEST FAILURE',
            ]),
        ]);

        try {
            $this->confirm($path);

            $this->fail(
                'Expected a database exception.'
            );
        } catch (QueryException $e) {
            $this->assertStringContainsString(
                'Intentional test failure',
                $e->getMessage()
            );
        }

        $this->assertDatabaseCount(
            'ppe_equipments',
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
            $this->defaultRow(),
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'ppe_equipment',
            $path
        );

        $this->service->confirm(
            'ppe_equipment',
            $path,
            $token,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $this->importLogCount()
        );

        $log = ActivityLog::query()
            ->where('module', 'Registar OZO')
            ->where('action', 'import')
            ->firstOrFail();

        $this->assertStringContainsString(
            'Ukupno obrađeno: 2.',
            $log->description
        );

        $this->assertStringContainsString(
            'Dodano: 1.',
            $log->description
        );

        $this->assertStringContainsString(
            'Preskočeno: 1.',
            $log->description
        );

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'ppe_equipment',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            1,
            $this->importLogCount()
        );
    }

    public function test_original_direct_import_remains_compatible(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $import = new PPEEquipmentImport(1);

        Excel::import(
            $import,
            $path
        );

        $this->assertSame(
            1,
            $import->created
        );

        $this->assertDatabaseHas(
            'ppe_equipments',
            [
                'user_id' => 1,
                'name' => 'Test zaštitne rukavice',
                'standard' => 'TEST NORMA',
                'duration_months' => 12,
                'is_active' => true,
            ]
        );
    }
}