<?php

namespace Tests\Feature;

use App\Imports\EmployeesImport;
use App\Models\ActivityLog;
use App\Models\Employee;
use App\Models\EmployeeCertificate;
use App\Models\User;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class EmployeesExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private User $owner;

    private array $files = [];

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
    | Supporting database tables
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
            'employees',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->string('name', 191);

                $table->string('job_title', 191)->nullable();
                $table->string('education', 191)->nullable();
                $table->string('place_of_birth', 191)->nullable();
                $table->string('name_of_parents', 191)->nullable();
                $table->string('address', 512)->nullable();
                $table->string('gender', 191)->nullable();
                $table->string('OIB', 191)->nullable();
                $table->string('phone', 191)->nullable();
                $table->string('email', 191)->nullable();
                $table->string('workplace', 191)->nullable();
                $table->string('organization_unit', 191)->nullable();
                $table->string('contract_type', 191)->nullable();

                $table->date('employeed_at')->nullable();
                $table->date('contract_ended_at')->nullable();

                $table->date(
                    'medical_examination_valid_from'
                )->nullable();

                $table->date(
                    'medical_examination_valid_until'
                )->nullable();

                $table->string('article', 256)->nullable();
                $table->string('remark', 1000)->nullable();

                $table->date(
                    'occupational_safety_valid_from'
                )->nullable();

                $table->date(
                    'fire_protection_valid_from'
                )->nullable();

                $table->date(
                    'fire_protection_statement_at'
                )->nullable();

                $table->date(
                    'evacuation_valid_from'
                )->nullable();

                $table->date('first_aid_valid_from')->nullable();
                $table->date('first_aid_valid_until')->nullable();

                $table->date(
                    'toxicology_valid_from'
                )->nullable();

                $table->date(
                    'toxicology_valid_until'
                )->nullable();

                $table->date(
                    'handling_flammable_materials_valid_from'
                )->nullable();

                $table->date(
                    'handling_flammable_materials_valid_until'
                )->nullable();

                $table->date(
                    'employers_authorization_valid_from'
                )->nullable();

                $table->date(
                    'employers_authorization_valid_until'
                )->nullable();

                $table->json('pdf')->nullable();

                $table->timestamps();
                $table->softDeletes();
            }
        );

        Schema::create(
            'employee_certificates',
            function (Blueprint $table): void {
                $table->id();

                $table->foreignId('employee_id')
                    ->constrained('employees')
                    ->cascadeOnDelete();

                $table->string('title', 255)->nullable();

                $table->date('valid_from')->nullable();
                $table->date('valid_until')->nullable();

                $table->timestamps();
            }
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Test data and helpers
    |--------------------------------------------------------------------------
    */

    private function createUser(
        int $id,
        string $role,
        ?int $parentId = null,
        ?array $permissions = null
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
            'quick_actions' => json_encode([
                'employees',
                'machines',
                'fires',
                'miscellaneous',
                'chemicals',
            ]),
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
            'Ime i prezime' => 'Test zaposlenik A',
            'OIB' => '01234567890',
            'Zanimanje' => 'Tehničar',
            'Školska sprema' => 'SSS',
            'Datum i mjesto rođenja' => '01.01.1990. Zagreb',
            'Ime oca/majke' => 'Test',
            'Spol' => 'M',
            'Adresa' => 'Test adresa',
            'Telefon' => '0911234567',
            'Email' => 'employee@example.test',
            'Radno mjesto' => 'Operater',
            'Organizacijska jedinica' => 'Proizvodnja',
            'Vrsta ugovora' => 'Neodređeno',
            'Datum zaposlenja' => '18.12.2026.',
            'Datum prekida ugovora' => null,
            'Liječnički pregled od' => '18.12.2026.',
            'Liječnički pregled do' => '18.12.2028.',
            'Članak 3 točke' => '1.',
            'ZNR od' => '18.12.2026.',
            'ZOP od' => '18.12.2026.',
            'ZOP izjava od' => '18.12.2026.',
            'Evakuacija od' => '18.12.2026.',
            'Prva pomoć od' => '18.12.2026.',
            'Toksikologija od' => null,
            'Toksikologija do' => null,
            'Rukovanje zapaljivim tvarima od' => null,
            'Rukovanje zapaljivim tvarima do' => null,
            'Ovlaštenik poslodavca od' => null,
            'Ovlaštenik poslodavca do' => null,
            'Napomena' => 'Test napomena',
            'Certifikat 1 naziv' => 'Test edukacija',
            'Certifikat 1 od' => '18.12.2026.',
            'Certifikat 1 do' => '18.12.2028.',
        ], $overrides);
    }

    private function workbook(
        array $rows,
        ?array $headers = null
    ): string {
        $spreadsheet = new Spreadsheet();

        $sheet = $spreadsheet->getActiveSheet();

        $sheet->setTitle('Uvoz');

        $sheet->setCellValue(
            'A1',
            'Predložak za uvoz zaposlenika'
        );

        $sheet->setCellValue(
            'A2',
            'Zaglavlje je u četvrtom retku.'
        );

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

        foreach ($headers as $index => $header) {
            $column = Coordinate::stringFromColumnIndex(
                $index + 1
            );

            $sheet->setCellValueExplicit(
                $column . '4',
                $header,
                DataType::TYPE_STRING
            );
        }

        foreach ($rows as $rowIndex => $row) {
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

                $coordinate = $column . ($rowIndex + 5);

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
            . 'znr-employees-import-'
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
            'employees',
            $path
        );

        return $this->service->confirm(
            'employees',
            $path,
            $token,
            $mode
        );
    }

    private function importLogCount(): int
    {
        return ActivityLog::query()
            ->where('module', 'Zaposlenici')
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
    | Preview and normal import
    |--------------------------------------------------------------------------
    */

    public function test_preview_does_not_create_employees_certificates_or_logs(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['created']
        );

        $this->assertSame(
            1,
            $result->certificateSummary()['created']
        );

        $this->assertDatabaseCount(
            'employees',
            0
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            0
        );

        $this->assertDatabaseCount(
            'activity_logs',
            0
        );
    }

    public function test_new_import_preserves_employee_fields_owner_and_certificates(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertSame(
            1,
            $result['certificates_created']
        );

        $employee = Employee::query()
            ->firstOrFail();

        $this->assertSame(
            1,
            (int) $employee->user_id
        );

        $this->assertSame(
            '01234567890',
            $employee->OIB
        );

        $this->assertSame(
            'Tehničar',
            $employee->job_title
        );

        $this->assertSame(
            'Proizvodnja',
            $employee->organization_unit
        );

        $this->assertSame(
            '2026-12-18',
            $employee->employeed_at?->format('Y-m-d')
        );

        $certificate = $employee->certificates()
            ->firstOrFail();

        $this->assertSame(
            'Test edukacija',
            $certificate->title
        );

        $this->assertSame(
            '2028-12-18',
            $certificate->valid_until?->format('Y-m-d')
        );
    }

    public function test_repeat_does_not_duplicate_employee_or_certificate(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($path);

        $result = $this->confirm($path);

        $this->assertSame(
            0,
            $result['created']
        );

        $this->assertSame(
            1,
            $result['unchanged']
        );

        $this->assertSame(
            1,
            $result['certificates_unchanged']
        );

        $this->assertDatabaseCount(
            'employees',
            1
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            1
        );
    }

    public function test_all_ten_certificates_are_imported(): void
    {
        $row = $this->defaultRow();

        for ($i = 1; $i <= 10; $i++) {
            $row["Certifikat {$i} naziv"] =
                "Edukacija {$i}";

            $row["Certifikat {$i} od"] =
                '18.12.2026.';

            $row["Certifikat {$i} do"] =
                '18.12.2028.';
        }

        $path = $this->workbook([$row]);

        $result = $this->confirm($path);

        $this->assertSame(
            10,
            $result['certificates_created']
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            10
        );
    }

    public function test_first_aid_is_imported_without_setting_expiry(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Prva pomoć od' => '19.12.2026.',
                'Prva pomoć do' => '19.12.2031.',
            ]),
        ]);

        $this->confirm($path);

        $employee = Employee::query()
            ->firstOrFail();

        $this->assertSame(
            '2026-12-19',
            $employee->first_aid_valid_from
                ?->format('Y-m-d')
        );

        $this->assertNull(
            $employee->first_aid_valid_until
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Employee identity
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_oib_in_excel_is_detected(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
            $this->defaultRow([
                'Ime i prezime' => 'Drugo ime',
            ]),
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['duplicates']
        );

        $this->assertSame(
            6,
            $result->rows()[1]['row']
        );

        $this->confirm($path);

        $this->assertDatabaseCount(
            'employees',
            1
        );
    }

    public function test_same_name_with_different_oib_is_allowed(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
            $this->defaultRow([
                'OIB' => '01234567891',
            ]),
        ]);

        $result = $this->confirm($path);

        $this->assertSame(
            2,
            $result['created']
        );

        $this->assertDatabaseCount(
            'employees',
            2
        );
    }

    public function test_missing_oib_uses_existing_email_phone_and_name_fallbacks(): void
    {
        $rows = [
            $this->defaultRow([
                'Ime i prezime' => 'Test Email',
                'OIB' => null,
                'Email' => 'fallback@example.test',
            ]),
            $this->defaultRow([
                'Ime i prezime' => 'Test Telefon',
                'OIB' => null,
                'Email' => null,
                'Telefon' => '0910000000',
            ]),
            $this->defaultRow([
                'Ime i prezime' => 'Test Ime',
                'OIB' => null,
                'Email' => null,
                'Telefon' => null,
            ]),
        ];

        $path = $this->workbook($rows);

        $this->assertSame(
            3,
            $this->confirm($path)['created']
        );

        $this->assertSame(
            3,
            $this->confirm($path)['unchanged']
        );

        $this->assertDatabaseCount(
            'employees',
            3
        );
    }

    public function test_same_name_with_mixed_oib_is_detected_as_possible_duplicate(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'OIB' => null,
                'Email' => null,
                'Telefon' => null,
            ]),
            $this->defaultRow([
                'OIB' => '01234567890',
                'Email' => 'another@example.test',
            ]),
        ]);

        $result = $this->service->preview(
            'employees',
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

        $this->confirm($path);

        $this->assertDatabaseCount(
            'employees',
            1
        );
    }

    public function test_ambiguous_existing_employee_is_not_updated(): void
    {
        Employee::create([
            'user_id' => 1,
            'name' => 'Test A',
            'OIB' => '01234567890',
        ]);

        Employee::create([
            'user_id' => 1,
            'name' => 'Test B',
            'OIB' => '01234567890',
        ]);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertSame(
            0,
            $result->summary()['updated']
        );

        $this->confirm($path);

        $this->assertDatabaseCount(
            'employees',
            2
        );
    }

    public function test_archived_employee_is_not_restored_or_duplicated(): void
    {
        $employee = Employee::create([
            'user_id' => 1,
            'name' => 'Test zaposlenik A',
            'OIB' => '01234567890',
        ]);

        DB::table('employees')
            ->where('id', $employee->id)
            ->update([
                'deleted_at' => now(),
            ]);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'employees',
                $path
            )->summary()['errors']
        );

        $this->confirm($path);

        $this->assertSame(
            1,
            Employee::withTrashed()->count()
        );

        $this->assertTrue(
            Employee::withTrashed()
                ->findOrFail($employee->id)
                ->trashed()
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            0
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Header, row and date validation
    |--------------------------------------------------------------------------
    */

    public function test_missing_name_reports_exact_excel_row(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Ime i prezime' => null,
            ]),
        ]);

        $result = $this->service->preview(
            'employees',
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

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_missing_required_header_blocks_confirmation(): void
    {
        $path = $this->workbook([
            ['OIB' => '01234567890'],
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['file_errors']
        );

        $this->assertDomainRejected(
            fn () => $this->confirm($path)
        );

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_duplicate_header_alias_blocks_confirmation(): void
    {
        $row = $this->defaultRow([
            'E-mail' => 'another@example.test',
        ]);

        $path = $this->workbook([$row]);

        $this->assertSame(
            1,
            $this->service->preview(
                'employees',
                $path
            )->summary()['file_errors']
        );

        $this->assertDomainRejected(
            fn () => $this->confirm($path)
        );
    }

    public function test_impossible_and_invalid_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Datum zaposlenja' => '31.02.2026.',
            ]),
            $this->defaultRow([
                'OIB' => '01234567891',
                'Liječnički pregled od' => 'neispravan datum',
            ]),
            $this->defaultRow([
                'OIB' => '01234567892',
                'Certifikat 1 do' => '29.02.2027.',
            ]),
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            3,
            $result->summary()['errors']
        );

        $this->assertSame(
            0,
            $result->summary()['created']
        );
    }

    public function test_numeric_and_two_digit_year_dates_are_preserved(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Datum zaposlenja' => '18.12.26.',
                'Liječnički pregled do' =>
                    Date::PHPToExcel(
                        new \DateTimeImmutable(
                            '2028-02-29'
                        )
                    ),
            ]),
        ]);

        $this->confirm($path);

        $employee = Employee::query()
            ->firstOrFail();

        $this->assertSame(
            '2026-12-18',
            $employee->employeed_at?->format('Y-m-d')
        );

        $this->assertSame(
            '2028-02-29',
            $employee->medical_examination_valid_until
                ?->format('Y-m-d')
        );
    }

    public function test_reversed_employee_and_certificate_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Datum prekida ugovora' => '17.12.2026.',
            ]),
            $this->defaultRow([
                'OIB' => '01234567891',
                'Liječnički pregled do' => '17.12.2026.',
            ]),
            $this->defaultRow([
                'OIB' => '01234567892',
                'Certifikat 1 do' => '17.12.2026.',
            ]),
        ]);

        $this->assertSame(
            3,
            $this->service->preview(
                'employees',
                $path
            )->summary()['errors']
        );
    }

    public function test_length_and_email_validation(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Ime i prezime' => str_repeat('A', 192),
            ]),
            $this->defaultRow([
                'OIB' => '01234567891',
                'Email' => 'nije-email',
            ]),
        ]);

        $this->assertSame(
            2,
            $this->service->preview(
                'employees',
                $path
            )->summary()['errors']
        );
    }

    public function test_corrected_file_imports_only_missing_employee(): void
    {
        $valid = $this->defaultRow();

        $invalid = $this->defaultRow([
            'Ime i prezime' => null,
            'OIB' => '01234567891',
        ]);

        $firstPath = $this->workbook([
            $valid,
            $invalid,
        ]);

        $this->assertSame(
            1,
            $this->confirm($firstPath)['created']
        );

        $invalid['Ime i prezime'] =
            'Test zaposlenik B';

        $correctedPath = $this->workbook([
            $valid,
            $invalid,
        ]);

        $counts = $this->confirm($correctedPath);

        $this->assertSame(
            1,
            $counts['created']
        );

        $this->assertSame(
            1,
            $counts['unchanged']
        );

        $this->assertDatabaseCount(
            'employees',
            2
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            2
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Certificate integrity
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_certificate_title_reports_row_error(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Certifikat 2 naziv' => 'Test edukacija',
                'Certifikat 2 od' => '18.12.2026.',
            ]),
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->confirm($path);

        $this->assertDatabaseCount(
            'employees',
            0
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            0
        );
    }

    public function test_certificate_date_without_title_is_rejected(): void
    {
        $path = $this->workbook([
            $this->defaultRow([
                'Certifikat 1 naziv' => null,
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'employees',
                $path
            )->summary()['errors']
        );
    }

    public function test_ambiguous_existing_certificate_is_not_updated(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($path);

        $employee = Employee::query()->firstOrFail();

        $employee->certificates()->create([
            'title' => 'Test edukacija',
        ]);

        $result = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['errors']
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            2
        );
    }

    public function test_certificate_only_change_is_classified_as_employee_update(): void
    {
        $first = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($first);

        $second = $this->workbook([
            $this->defaultRow([
                'Certifikat 1 do' => '18.12.2030.',
            ]),
        ]);

        $preview = $this->service->preview(
            'employees',
            $second
        );

        $this->assertSame(
            1,
            $preview->summary()['updated']
        );

        $this->assertSame(
            1,
            $preview->certificateSummary()['updated']
        );

        $counts = $this->confirm($second);

        $this->assertSame(
            1,
            $counts['updated']
        );

        $this->assertSame(
            1,
            $counts['certificates_updated']
        );

        $this->assertSame(
            '2030-12-18',
            EmployeeCertificate::query()
                ->firstOrFail()
                ->valid_until?->format('Y-m-d')
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            1
        );
    }

    public function test_new_only_does_not_modify_existing_employee_or_certificates(): void
    {
        $first = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($first);

        $second = $this->workbook([
            $this->defaultRow([
                'Radno mjesto' => 'Novo radno mjesto',
                'Certifikat 1 do' => '18.12.2030.',
                'Certifikat 2 naziv' => 'Nova edukacija',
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

        $this->assertSame(
            'Operater',
            Employee::query()
                ->firstOrFail()
                ->workplace
        );

        $this->assertSame(
            '2028-12-18',
            EmployeeCertificate::query()
                ->firstOrFail()
                ->valid_until?->format('Y-m-d')
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            1
        );
    }

    public function test_update_preserves_empty_employee_cells_certificate_dates_and_pdf(): void
    {
        $first = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($first);

        $employee = Employee::query()
            ->firstOrFail();

        $employee->update([
            'pdf' => ['employees/existing.pdf'],
        ]);

        $second = $this->workbook([
            $this->defaultRow([
                'Adresa' => null,
                'Datum zaposlenja' => null,
                'Radno mjesto' => 'Novo radno mjesto',
                'Certifikat 1 od' => null,
                'Certifikat 1 do' => null,
            ]),
        ]);

        $this->confirm($second);

        $employee->refresh();

        $this->assertSame(
            'Test adresa',
            $employee->address
        );

        $this->assertSame(
            '2026-12-18',
            $employee->employeed_at?->format('Y-m-d')
        );

        $this->assertSame(
            'Novo radno mjesto',
            $employee->workplace
        );

        $this->assertSame(
            ['employees/existing.pdf'],
            $employee->pdf
        );

        $certificate = $employee->certificates()
            ->firstOrFail();

        $this->assertSame(
            '2026-12-18',
            $certificate->valid_from?->format('Y-m-d')
        );

        $this->assertSame(
            '2028-12-18',
            $certificate->valid_until?->format('Y-m-d')
        );
    }

    public function test_certificate_date_is_validated_against_preserved_existing_date(): void
    {
        $this->confirm(
            $this->workbook([
                $this->defaultRow(),
            ])
        );

        $path = $this->workbook([
            $this->defaultRow([
                'Certifikat 1 od' => null,
                'Certifikat 1 do' => '01.01.2020.',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->service->preview(
                'employees',
                $path
            )->summary()['errors']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant isolation and permissions
    |--------------------------------------------------------------------------
    */

    public function test_other_organization_employee_and_certificate_are_not_matched(): void
    {
        /*
        * Prvo se prijavljujemo kao glavni korisnik
        * druge organizacije.
        */
        $foreignOwner = User::query()->findOrFail(2);

        Auth::setUser($foreignOwner);

        try {
            $foreignEmployee = Employee::create([
                'user_id' => 2,
                'name' => 'Druga organizacija',
                'OIB' => '01234567890',
            ]);

            $foreignCertificate =
                $foreignEmployee->certificates()->create([
                    'title' => 'Test edukacija',
                    'valid_until' => '2025-12-18',
                ]);

            /*
            * Provjera da testni zaposlenik stvarno
            * pripada drugoj organizaciji.
            */
            $this->assertSame(
                2,
                (int) $foreignEmployee->fresh()->user_id
            );

            $this->assertDatabaseHas(
                'employees',
                [
                    'id' => $foreignEmployee->id,
                    'user_id' => 2,
                    'OIB' => '01234567890',
                ]
            );
        } finally {
            /*
            * Vraćamo se u prvu organizaciju
            * iz koje izvršavamo Excel import.
            */
            Auth::setUser($this->owner);
        }

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        /*
        * Zaposlenik s istim OIB-om u drugoj
        * organizaciji ne smije utjecati na pregled.
        */
        $preview = $this->service->preview(
            'employees',
            $path
        );

        $this->assertSame(
            1,
            $preview->summary()['created']
        );

        $this->assertSame(
            0,
            $preview->summary()['updated']
        );

        $this->assertSame(
            0,
            $preview->summary()['errors']
        );

        /*
        * Potvrda stvarnog uvoza.
        */
        $result = $this->confirm($path);

        $this->assertSame(
            1,
            $result['created']
        );

        $this->assertSame(
            1,
            $result['certificates_created']
        );

        /*
        * Zaposlenik druge organizacije
        * mora ostati nepromijenjen.
        */
        $this->assertSame(
            'Druga organizacija',
            $foreignEmployee->fresh()->name
        );

        $this->assertSame(
            2,
            (int) $foreignEmployee->fresh()->user_id
        );

        /*
        * Certifikat druge organizacije
        * također mora ostati nepromijenjen.
        */
        $this->assertSame(
            '2025-12-18',
            $foreignCertificate->fresh()
                ->valid_until?->format('Y-m-d')
        );

        /*
        * Novi zaposlenik mora pripadati
        * prvoj organizaciji.
        */
        $this->assertDatabaseHas(
            'employees',
            [
                'user_id' => 1,
                'name' => 'Test zaposlenik A',
                'OIB' => '01234567890',
            ]
        );

        $this->assertDatabaseCount(
            'employees',
            2
        );

        $this->assertDatabaseCount(
            'employee_certificates',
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
                'employees' => [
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

        $this->confirm($path);

        $this->assertDatabaseHas(
            'employees',
            [
                'user_id' => 1,
                'OIB' => '01234567890',
            ]
        );

        $this->assertDatabaseHas(
            'activity_logs',
            [
                'user_id' => 3,
                'owner_id' => 1,
                'module' => 'Zaposlenici',
                'action' => 'import',
            ]
        );
    }

    public function test_user_without_create_permission_cannot_preview(): void
    {
        $user = $this->createUser(
            3,
            'org_user',
            1,
            [
                'employees' => ['view'],
            ]
        );

        Auth::setUser($user);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->assertForbidden(
            fn () => $this->service->preview(
                'employees',
                $path
            )
        );

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_create_only_user_cannot_confirm_update_mode(): void
    {
        $user = $this->createUser(
            3,
            'org_user',
            1,
            [
                'employees' => [
                    'view',
                    'create',
                ],
            ]
        );

        Auth::setUser($user);

        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            1,
            $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_only'
            )['created']
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Stale preview and transactional integrity
    |--------------------------------------------------------------------------
    */

    public function test_changed_employee_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($path);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        Employee::query()
            ->firstOrFail()
            ->update([
                'workplace' => 'Ručna promjena',
            ]);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            'Ručna promjena',
            Employee::query()
                ->firstOrFail()
                ->workplace
        );
    }

    public function test_changed_certificate_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $this->confirm($path);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        EmployeeCertificate::query()
            ->firstOrFail()
            ->update([
                'valid_until' => '2030-01-01',
            ]);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertSame(
            '2030-01-01',
            EmployeeCertificate::query()
                ->firstOrFail()
                ->valid_until?->format('Y-m-d')
        );
    }

    public function test_changed_excel_file_invalidates_preview(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        $changed = $this->workbook([
            $this->defaultRow([
                'Radno mjesto' => 'Promjena Excela',
            ]),
        ]);

        copy($changed, $path);

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_preview_token_cannot_be_used_by_another_user(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        Auth::setUser(
            User::query()->findOrFail(2)
        );

        $this->assertDomainRejected(
            fn () => $this->service->confirm(
                'employees',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $path = $this->workbook([
            $this->defaultRow(),
        ]);

        $token = $this->service->prepare(
            'employees',
            $path
        );

        $this->travel(16)->minutes();

        try {
            $this->assertDomainRejected(
                fn () => $this->service->confirm(
                    'employees',
                    $path,
                    $token,
                    'new_and_update'
                )
            );
        } finally {
            $this->travelBack();
        }

        $this->assertDatabaseCount(
            'employees',
            0
        );
    }

    public function test_failed_certificate_insert_rolls_back_employees_certificates_and_logs(): void
    {
        DB::unprepared("
            CREATE TRIGGER employee_certificate_test_failure
            BEFORE INSERT ON employee_certificates
            WHEN NEW.title = 'TEST FAILURE'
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
                'Ime i prezime' => 'Test zaposlenik B',
                'OIB' => '01234567891',
                'Certifikat 1 naziv' => 'TEST FAILURE',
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
            'employees',
            0
        );

        $this->assertDatabaseCount(
            'employee_certificates',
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
            'employees',
            $path
        );

        $this->service->confirm(
            'employees',
            $path,
            $token,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $this->importLogCount()
        );

        $log = ActivityLog::query()
            ->where('module', 'Zaposlenici')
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
                'employees',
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

        $import = new EmployeesImport();

        Excel::import(
            $import,
            $path
        );

        $this->assertSame(
            1,
            $import->created
        );

        $this->assertSame(
            1,
            $import->certificatesCreated
        );

        $this->assertDatabaseCount(
            'employees',
            1
        );

        $this->assertDatabaseCount(
            'employee_certificates',
            1
        );
    }
}