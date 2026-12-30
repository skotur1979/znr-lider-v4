<?php

namespace Tests\Feature;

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

class MachinesExcelImportIntegrityTest extends TestCase
{
    private ExcelImportService $service;

    private const HEADERS = [
        'Naziv', 'Proizvođač', 'Tvornički broj', 'Inventarni broj',
        'Vrijedi od', 'Vrijedi do', 'Ispitao', 'Broj izvještaja',
        'Lokacija', 'Napomena',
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
            throw new \RuntimeException('Unsafe test database configuration.');
        }

        if (DB::connection()->getDriverName() !== 'sqlite') {
            throw new \RuntimeException('SQLite is required.');
        }

        $database = collect(DB::select('PRAGMA database_list'))
            ->firstWhere('name', 'main');

        if (! $database || $database->file !== '') {
            throw new \RuntimeException('In-memory SQLite is required.');
        }

        DB::statement('PRAGMA foreign_keys = ON');

        Storage::fake('local');
        Storage::fake('public');

        session()->start();

        $this->createTables();

        $owner = $this->createUser(1, 'org_admin');
        $this->createUser(2, 'org_admin');

        Auth::setUser($owner);

        $this->service = app(ExcelImportService::class);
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
            $table->foreignId('user_id')->nullable()
                ->constrained('users')->nullOnDelete();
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
            'organization_name' => 'Test organization ' . ($parentId ?? $id),
            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => false,
            'is_active' => true,
            'account_status' => 'active',
            'quick_actions' => json_encode(['machines']),
            'module_permissions' => $permissions === null
                ? null : json_encode($permissions),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return User::query()->findOrFail($id);
    }

    private function machine(array $overrides = []): Machine
    {
        $id = DB::table('machines')->insertGetId(array_replace([
            'user_id' => 1,
            'name' => 'Machine A',
            'manufacturer' => 'Manufacturer',
            'factory_number' => 'T-001',
            'inventory_number' => 'INV-001',
            'examination_valid_from' => '2026-12-18',
            'examination_valid_until' => '2029-12-18',
            'examined_by' => 'Examiner',
            'report_number' => 'REPORT-001',
            'location' => 'Hala 1',
            'remark' => 'Original remark',
            'pdf' => null,
            'deleted_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));

        return Machine::withTrashed()->findOrFail($id);
    }

    private function row(array $overrides = []): array
    {
        return array_values(array_replace([
            'name' => 'Machine A',
            'manufacturer' => 'Manufacturer',
            'factory_number' => 'T-001',
            'inventory_number' => 'INV-001',
            'from' => '18.12.2026.',
            'until' => '18.12.2029.',
            'examined_by' => 'Examiner',
            'report_number' => 'REPORT-001',
            'location' => 'Hala 1',
            'remark' => 'Original remark',
        ], $overrides));
    }

    private function workbook(
        array $rows,
        array $headers = self::HEADERS,
        ?string $path = null
    ): string {
        if ($path === null) {
            Storage::disk('local')->makeDirectory('excel-import-tests');

            $path = Storage::disk('local')->path(
                'excel-import-tests/' . Str::uuid() . '.xlsx'
            );
        }

        $book = new Spreadsheet();

        try {
            $sheet = $book->getActiveSheet();
            $sheet->setCellValue('A1', 'Test Excel import');
            $sheet->setCellValue('A2', 'Header in row 4');
            $sheet->setCellValue('A3', 'Data starts in row 5');

            foreach (array_merge([$headers], $rows) as $index => $row) {
                foreach (array_values($row) as $column => $value) {
                    if ($value === null) {
                        continue;
                    }

                    $cell = Coordinate::stringFromColumnIndex(
                        $column + 1
                    ) . ($index + 4);

                    if (is_string($value)) {
                        $sheet->setCellValueExplicit(
                            $cell,
                            $value,
                            DataType::TYPE_STRING
                        );
                    } else {
                        $sheet->setCellValue($cell, $value);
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
        $token = $this->service->prepare('machines', $path);

        return $this->service->confirm(
            'machines',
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

            DB::table('activity_logs')
                ->orderBy('id')
                ->get()
                ->map(fn ($row) => (array) $row)
                ->all(),
        ];
    }

    private function assertUnchanged(array $before): void
    {
        $this->assertSame($before, $this->snapshot());
    }

    private function assertDomainError(
        callable $action,
        string $message
    ): void {
        try {
            $action();

            $this->fail('Expected import rejection.');
        } catch (DomainException $exception) {
            $this->assertStringContainsString(
                $message,
                $exception->getMessage()
            );
        }
    }

    private function assertForbidden(callable $action): void
    {
        try {
            $action();

            $this->fail('Expected HTTP 403.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Preview and basic import
    |--------------------------------------------------------------------------
    */

    public function test_preview_does_not_write_to_database_or_activity_log(): void
    {
        $this->machine();

        $path = $this->workbook([
            $this->row(['location' => 'New location']),

            $this->row([
                'name' => 'Machine B',
                'factory_number' => 'T-002',
            ]),
        ]);

        $before = $this->snapshot();

        $token = $this->service->prepare('machines', $path);
        $preview = $this->service->current($token);

        $this->assertNotNull($preview);
        $this->assertSame(2, $preview['summary']['total']);
        $this->assertSame(1, $preview['summary']['created']);
        $this->assertSame(1, $preview['summary']['updated']);

        $this->assertUnchanged($before);
    }

    public function test_new_records_are_imported_with_correct_owner(): void
    {
        $path = $this->workbook([$this->row()]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 0,
        ], $this->confirm($path));

        $this->assertDatabaseHas('machines', [
            'user_id' => 1,
            'name' => 'Machine A',
            'factory_number' => 'T-001',
            'location' => 'Hala 1',
            'report_number' => 'REPORT-001',
        ]);

        $machine = Machine::query()->sole();

        $this->assertSame(
            '2026-12-18',
            $machine->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2029-12-18',
            $machine->examination_valid_until->format('Y-m-d')
        );
    }

    public function test_repeated_import_does_not_create_duplicates(): void
    {
        $path = $this->workbook([$this->row()]);

        $this->confirm($path);

        $this->assertSame([
            'created' => 0,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 0,
        ], $this->confirm($path));

        $this->assertSame(1, Machine::withTrashed()->count());
    }

    public function test_corrected_file_imports_only_missing_records(): void
    {
        $invalid = $this->row([
            'name' => 'Machine B',
            'factory_number' => 'T-002',
            'location' => null,
        ]);

        $path = $this->workbook([
            $this->row(),
            $invalid,
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 0,
            'skipped' => 1,
        ], $this->confirm($path));

        $valid = $this->row([
            'name' => 'Machine B',
            'factory_number' => 'T-002',
            'location' => 'Hala 2',
        ]);

        $path = $this->workbook([
            $this->row(),
            $valid,
        ]);

        $this->assertSame([
            'created' => 1,
            'updated' => 0,
            'unchanged' => 1,
            'skipped' => 0,
        ], $this->confirm($path));

        $this->assertSame(2, Machine::withTrashed()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Validation and errors
    |--------------------------------------------------------------------------
    */

    public function test_duplicate_rows_are_identified_and_skipped(): void
    {
        $path = $this->workbook([
            $this->row(),
            $this->row(),
        ]);

        $result = $this->service->preview('machines', $path);

        $this->assertSame(1, $result->summary()['duplicates']);
        $this->assertSame(6, $result->rows()[1]['row']);
        $this->assertSame('duplicate', $result->rows()[1]['status']);

        $counts = $this->confirm($path);

        $this->assertSame(1, $counts['created']);
        $this->assertSame(1, $counts['skipped']);
        $this->assertSame(1, Machine::withTrashed()->count());
    }

    public function test_missing_required_fields_are_reported_with_row_numbers(): void
    {
        $path = $this->workbook([
            $this->row(['name' => null]),
            $this->row(['location' => null]),
            $this->row(['from' => null]),
            $this->row(['until' => null]),
        ]);

        $result = $this->service->preview('machines', $path);

        $this->assertSame(4, $result->summary()['errors']);

        $this->assertSame(
            [5, 6, 7, 8],
            array_column($result->rows(), 'row')
        );

        $this->assertSame(4, $this->confirm($path)['skipped']);

        $this->assertDatabaseCount('machines', 0);
    }

    public function test_invalid_header_blocks_entire_import(): void
    {
        $headers = self::HEADERS;
        $headers[8] = 'Invalid column';

        $path = $this->workbook([$this->row()], $headers);

        $token = $this->service->prepare('machines', $path);

        $this->assertSame(
            1,
            $this->service->current($token)['summary']['file_errors']
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_only'
            ),
            'neispravnu strukturu'
        );

        $this->assertUnchanged($before);
    }

    public function test_invalid_date_text_and_reversed_dates_are_rejected(): void
    {
        $path = $this->workbook([
            $this->row(['from' => 'INVALID-DATE-XYZ']),
            $this->row(['until' => '17.12.2026.']),
        ]);

        $result = $this->service->preview('machines', $path);

        $this->assertSame(2, $result->summary()['errors']);
        $this->assertSame(2, $this->confirm($path)['skipped']);

        $this->assertDatabaseCount('machines', 0);
    }

    public function test_impossible_calendar_date_is_rejected(): void
    {
        $path = $this->workbook([
            $this->row(['from' => '31.02.2027.']),
        ]);

        $result = $this->service->preview('machines', $path);

        $this->assertSame(1, $result->summary()['errors']);
        $this->assertSame(0, $result->summary()['created']);

        $this->assertDatabaseCount('machines', 0);
    }

    public function test_excel_numeric_dates_are_preserved(): void
    {
        $path = $this->workbook([
            $this->row([
                'from' => Date::PHPToExcel(
                    new \DateTimeImmutable('2026-12-18')
                ),

                'until' => Date::PHPToExcel(
                    new \DateTimeImmutable('2029-12-18')
                ),
            ]),
        ]);

        $this->assertSame(1, $this->confirm($path)['created']);

        $machine = Machine::query()->sole();

        $this->assertSame(
            '2026-12-18',
            $machine->examination_valid_from->format('Y-m-d')
        );

        $this->assertSame(
            '2029-12-18',
            $machine->examination_valid_until->format('Y-m-d')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Existing records and update modes
    |--------------------------------------------------------------------------
    */

    public function test_new_only_does_not_update_existing_record(): void
    {
        $machine = $this->machine();

        $path = $this->workbook([
            $this->row(['location' => 'Hala 2']),

            $this->row([
                'name' => 'Machine B',
                'factory_number' => 'T-002',
            ]),
        ]);

        $counts = $this->confirm($path);

        $this->assertSame(1, $counts['created']);
        $this->assertSame(0, $counts['updated']);
        $this->assertSame(1, $counts['skipped']);

        $this->assertSame('Hala 1', $machine->fresh()->location);
    }

    public function test_update_mode_updates_existing_record_without_duplicate(): void
    {
        $machine = $this->machine();

        $path = $this->workbook([
            $this->row(['location' => 'Hala 2']),
        ]);

        $counts = $this->confirm($path, 'new_and_update');

        $this->assertSame(1, $counts['updated']);
        $this->assertSame(0, $counts['created']);

        $this->assertSame('Hala 2', $machine->fresh()->location);

        $this->assertSame(1, Machine::withTrashed()->count());
    }

    public function test_empty_optional_cells_do_not_delete_existing_data(): void
    {
        $machine = $this->machine([
            'pdf' => json_encode(['machines/test.pdf']),
        ]);

        $path = $this->workbook([
            $this->row([
                'manufacturer' => null,
                'inventory_number' => null,
                'examined_by' => null,
                'report_number' => null,
                'remark' => null,
                'location' => 'Hala 2',
            ]),
        ]);

        $this->assertSame(
            1,
            $this->confirm($path, 'new_and_update')['updated']
        );

        $this->assertDatabaseHas('machines', [
            'id' => $machine->id,
            'manufacturer' => 'Manufacturer',
            'inventory_number' => 'INV-001',
            'examined_by' => 'Examiner',
            'report_number' => 'REPORT-001',
            'remark' => 'Original remark',
            'location' => 'Hala 2',
        ]);

        $this->assertSame(
            ['machines/test.pdf'],
            $machine->fresh()->pdf
        );
    }

    public function test_archived_record_is_not_updated_restored_or_duplicated(): void
    {
        $machine = $this->machine([
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row(['location' => 'Hala 2']),
        ]);

        $this->assertSame(
            1,
            $this->service->preview('machines', $path)->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm($path, 'new_and_update')['skipped']
        );

        $archived = Machine::withTrashed()->findOrFail(
            $machine->id
        );

        $this->assertTrue($archived->trashed());

        $this->assertSame('Hala 1', $archived->location);

        $this->assertSame(1, Machine::withTrashed()->count());
    }

    public function test_ambiguous_existing_identity_is_not_updated(): void
    {
        $first = $this->machine();

        $second = $this->machine([
            'location' => 'Other location',
        ]);

        $path = $this->workbook([
            $this->row(['location' => 'New location']),
        ]);

        $this->assertSame(
            1,
            $this->service->preview('machines', $path)->summary()['errors']
        );

        $this->assertSame(
            1,
            $this->confirm($path, 'new_and_update')['skipped']
        );

        $this->assertSame('Hala 1', $first->fresh()->location);

        $this->assertSame(
            'Other location',
            $second->fresh()->location
        );

        $this->assertSame(2, Machine::withTrashed()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant isolation and permissions
    |--------------------------------------------------------------------------
    */

    public function test_other_organization_records_are_not_updated_or_matched(): void
    {
        $foreign = $this->machine([
            'user_id' => 2,
            'location' => 'Foreign location',
        ]);

        $path = $this->workbook([$this->row()]);

        $this->assertSame(
            1,
            $this->service->preview('machines', $path)->summary()['created']
        );

        $this->assertSame(
            1,
            $this->confirm($path, 'new_and_update')['created']
        );

        $this->assertSame(
            'Foreign location',
            $foreign->fresh()->location
        );

        $this->assertDatabaseHas('machines', [
            'user_id' => 1,
            'name' => 'Machine A',
            'factory_number' => 'T-001',
        ]);

        $this->assertSame(2, Machine::withTrashed()->count());
    }

    public function test_subuser_import_belongs_to_owner_not_subuser(): void
    {
        Auth::setUser(
            $this->createUser(3, 'org_user', 1, [
                'machines' => ['view', 'create'],
            ])
        );

        $this->assertSame(
            1,
            $this->confirm(
                $this->workbook([$this->row()])
            )['created']
        );

        $this->assertDatabaseHas('machines', [
            'user_id' => 1,
            'name' => 'Machine A',
        ]);

        $this->assertDatabaseMissing('machines', [
            'user_id' => 3,
        ]);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'Radna oprema',
            'action' => 'import',
            'user_id' => 3,
            'owner_id' => 1,
        ]);
    }

    public function test_user_without_create_permission_cannot_import(): void
    {
        Auth::setUser(
            $this->createUser(3, 'org_user', 1, [
                'machines' => ['view'],
            ])
        );

        $path = $this->workbook([$this->row()]);

        $before = $this->snapshot();

        $this->assertForbidden(
            fn () => $this->service->prepare('machines', $path)
        );

        $this->assertUnchanged($before);
    }

    public function test_revoked_create_permission_blocks_confirmation(): void
    {
        $user = $this->createUser(3, 'org_user', 1, [
            'machines' => ['view', 'create'],
        ]);

        Auth::setUser($user);

        $path = $this->workbook([$this->row()]);

        $token = $this->service->prepare('machines', $path);

        DB::table('users')
            ->where('id', 3)
            ->update([
                'module_permissions' => json_encode([
                    'machines' => ['view'],
                ]),
            ]);

        Auth::setUser($user->fresh());

        $before = $this->snapshot();

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_only'
            )
        );

        $this->assertUnchanged($before);
    }

    public function test_user_without_update_permission_cannot_confirm_update_mode(): void
    {
        $this->machine();

        Auth::setUser(
            $this->createUser(3, 'org_user', 1, [
                'machines' => ['view', 'create'],
            ])
        );

        $path = $this->workbook([
            $this->row(['location' => 'Hala 2']),
        ]);

        $token = $this->service->prepare('machines', $path);

        $before = $this->snapshot();

        $this->assertForbidden(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_and_update'
            )
        );

        $this->assertUnchanged($before);
    }

    /*
    |--------------------------------------------------------------------------
    | Preview integrity and confirmation security
    |--------------------------------------------------------------------------
    */

    public function test_changed_database_record_invalidates_preview(): void
    {
        $machine = $this->machine();

        $path = $this->workbook([
            $this->row(['location' => 'Excel change']),

            $this->row([
                'name' => 'Machine B',
                'factory_number' => 'T-002',
            ]),
        ]);

        $token = $this->service->prepare('machines', $path);

        DB::table('machines')
            ->where('id', $machine->id)
            ->update([
                'location' => 'Manual change',
            ]);

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_and_update'
            ),
            'Podaci su promijenjeni nakon pregleda'
        );

        $this->assertUnchanged($before);

        $this->assertSame(
            'Manual change',
            $machine->fresh()->location
        );
    }

    public function test_changed_file_invalidates_preview(): void
    {
        $path = $this->workbook([$this->row()]);

        $token = $this->service->prepare('machines', $path);

        $this->workbook(
            [$this->row(['location' => 'Changed Excel'])],
            self::HEADERS,
            $path
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_only'
            ),
            'Excel datoteka je promijenjena'
        );

        $this->assertUnchanged($before);
    }

    public function test_preview_token_cannot_be_used_by_another_user(): void
    {
        $path = $this->workbook([$this->row()]);

        $token = $this->service->prepare('machines', $path);

        $before = $this->snapshot();

        $subuser = $this->createUser(3, 'org_user', 1, [
            'machines' => ['view', 'create'],
        ]);

        foreach ([User::findOrFail(2), $subuser] as $user) {
            Auth::setUser($user);

            $this->assertNull(
                $this->service->current($token)
            );

            $this->assertDomainError(
                fn () => $this->service->confirm(
                    'machines',
                    $path,
                    $token,
                    'new_only'
                ),
                'Pregled je istekao'
            );

            $this->assertUnchanged($before);
        }
    }

    public function test_confirmed_token_cannot_be_reused(): void
    {
        $path = $this->workbook([$this->row()]);

        $token = $this->service->prepare('machines', $path);

        $this->service->confirm(
            'machines',
            $path,
            $token,
            'new_only'
        );

        $this->assertNull(
            $this->service->current($token)
        );

        $before = $this->snapshot();

        $this->assertDomainError(
            fn () => $this->service->confirm(
                'machines',
                $path,
                $token,
                'new_only'
            ),
            'Pregled je istekao'
        );

        $this->assertUnchanged($before);
    }

    public function test_expired_preview_cannot_be_confirmed(): void
    {
        $path = $this->workbook([$this->row()]);

        $token = $this->service->prepare('machines', $path);

        $before = $this->snapshot();

        $this->travel(16)->minutes();

        try {
            $this->assertNull(
                $this->service->current($token)
            );

            $this->assertDomainError(
                fn () => $this->service->confirm(
                    'machines',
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

    /*
    |--------------------------------------------------------------------------
    | Activity logging
    |--------------------------------------------------------------------------
    */

    public function test_confirmed_import_logs_correct_counts_once(): void
    {
        $path = $this->workbook([
            $this->row(),
            $this->row(),
            $this->row(['location' => null]),
        ]);

        $this->confirm($path);

        $logs = DB::table('activity_logs')
            ->where('module', 'Radna oprema')
            ->where('action', 'import')
            ->get();

        $this->assertCount(1, $logs);

        $log = $logs->first();

        $this->assertSame(1, (int) $log->user_id);
        $this->assertSame(1, (int) $log->owner_id);

        $this->assertStringContainsString(
            'Ukupno obrađeno: 3.',
            $log->description
        );

        $this->assertStringContainsString(
            'Dodano: 1.',
            $log->description
        );

        $this->assertStringContainsString(
            'Preskočeno: 2.',
            $log->description
        );
    }

    public function test_same_name_without_factory_number_and_different_reports_are_imported(): void
    {
        $path = $this->workbook([
            $this->row([
                'name' => 'DIZALICA - SIROVINA',
                'manufacturer' => 'RWM',
                'factory_number' => null,
                'inventory_number' => 'KB-126-0497',
                'report_number' => 'RO-11/2025/263500/de',
            ]),
            $this->row([
                'name' => 'DIZALICA - SIROVINA',
                'manufacturer' => 'VULKAN, MINOR500/2',
                'factory_number' => null,
                'inventory_number' => 'KB-126-0496',
                'report_number' => 'RO-11/2025/263497/5d',
            ]),
        ]);

        $result = $this->service->preview(
            'machines',
            $path
        );

        $this->assertSame(
            2,
            $result->summary()['created']
        );

        $this->assertSame(
            0,
            $result->summary()['duplicates']
        );

        $this->assertSame(
            2,
            $this->confirm($path)['created']
        );

        $this->assertDatabaseHas('machines', [
            'user_id' => 1,
            'name' => 'DIZALICA - SIROVINA',
            'inventory_number' => 'KB-126-0497',
            'report_number' => 'RO-11/2025/263500/de',
        ]);

        $this->assertDatabaseHas('machines', [
            'user_id' => 1,
            'name' => 'DIZALICA - SIROVINA',
            'inventory_number' => 'KB-126-0496',
            'report_number' => 'RO-11/2025/263497/5d',
        ]);

        $this->assertSame(
            2,
            $this->confirm($path)['unchanged']
        );

        $this->assertSame(
            2,
            Machine::withTrashed()->count()
        );
    }

    public function test_different_reports_distinguish_machines_without_factory_and_inventory_numbers(): void
    {
        $path = $this->workbook([
            $this->row([
                'factory_number' => null,
                'inventory_number' => null,
                'report_number' => 'REPORT-A',
            ]),
            $this->row([
                'factory_number' => null,
                'inventory_number' => null,
                'report_number' => 'REPORT-B',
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
            Machine::withTrashed()->count()
        );
    }

    public function test_missing_factory_number_and_same_report_are_duplicates(): void
    {
        $path = $this->workbook([
            $this->row([
                'factory_number' => null,
                'report_number' => 'REPORT-A',
            ]),
            $this->row([
                'factory_number' => '-',
                'report_number' => 'REPORT-A',
            ]),
        ]);

        $result = $this->service->preview(
            'machines',
            $path
        );

        $this->assertSame(
            1,
            $result->summary()['duplicates']
        );

        $this->assertSame(
            1,
            $this->confirm($path)['created']
        );

        $this->assertSame(
            1,
            Machine::withTrashed()->count()
        );
    }

    public function test_new_report_updates_machine_with_known_factory_number(): void
    {
        $machine = $this->machine([
            'factory_number' => 'T-001',
            'report_number' => 'OLD-REPORT',
            'pdf' => json_encode([
                'machines/test.pdf',
            ]),
        ]);

        $path = $this->workbook([
            $this->row([
                'factory_number' => 'T-001',
                'report_number' => 'NEW-REPORT',
                'from' => '20.12.2026.',
                'until' => '20.12.2029.',
            ]),
        ]);

        $counts = $this->confirm(
            $path,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['updated']
        );

        $this->assertSame(
            0,
            $counts['created']
        );

        $this->assertSame(
            'NEW-REPORT',
            $machine->fresh()->report_number
        );

        $this->assertSame(
            ['machines/test.pdf'],
            $machine->fresh()->pdf
        );

        $this->assertSame(
            1,
            Machine::withTrashed()->count()
        );
    }

    public function test_correct_existing_machine_is_selected_by_report_when_factory_number_is_missing(): void
    {
        $first = $this->machine([
            'factory_number' => null,
            'report_number' => 'REPORT-A',
            'location' => 'Hala 1',
        ]);

        $second = $this->machine([
            'factory_number' => null,
            'report_number' => 'REPORT-B',
            'location' => 'Hala 2',
        ]);

        $path = $this->workbook([
            $this->row([
                'factory_number' => null,
                'report_number' => 'REPORT-B',
                'location' => 'Hala 3',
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
            'Hala 1',
            $first->fresh()->location
        );

        $this->assertSame(
            'Hala 3',
            $second->fresh()->location
        );

        $this->assertSame(
            2,
            Machine::withTrashed()->count()
        );
    }

    public function test_archived_machine_without_factory_number_blocks_only_matching_report(): void
    {
        $archived = $this->machine([
            'factory_number' => null,
            'report_number' => 'REPORT-A',
            'deleted_at' => now(),
        ]);

        $path = $this->workbook([
            $this->row([
                'factory_number' => null,
                'report_number' => 'REPORT-A',
            ]),
            $this->row([
                'factory_number' => null,
                'report_number' => 'REPORT-B',
            ]),
        ]);

        $counts = $this->confirm(
            $path,
            'new_and_update'
        );

        $this->assertSame(
            1,
            $counts['created']
        );

        $this->assertSame(
            1,
            $counts['skipped']
        );

        $this->assertTrue(
            Machine::withTrashed()
                ->findOrFail($archived->id)
                ->trashed()
        );

        $this->assertDatabaseHas('machines', [
            'report_number' => 'REPORT-B',
            'deleted_at' => null,
        ]);

        $this->assertSame(
            2,
            Machine::withTrashed()->count()
        );
    }
}