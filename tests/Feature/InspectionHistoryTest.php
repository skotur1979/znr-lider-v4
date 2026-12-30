<?php

namespace Tests\Feature;

use App\Filament\RelationManagers\InspectionHistoriesRelationManager;
use App\Filament\Resources\Machines\Pages\EditMachine;
use App\Filament\Resources\Machines\Pages\ViewMachine;
use App\Filament\Resources\Miscellaneouses\Pages\EditMiscellaneous;
use App\Filament\Resources\Miscellaneouses\Pages\ViewMiscellaneous;
use App\Models\InspectionHistory;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;
use App\Models\WorkLocation;
use App\Services\InspectionHistoryService;
use App\Services\StorageQuotaService;
use App\Services\WorkLocationAssignmentService;
use App\Support\InspectionHistoryAttachment;
use App\Support\InspectionUploadFilename;
use App\Support\SecureFilePreview;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

class InspectionHistoryTest extends TestCase
{
    private InspectionHistoryService $service;

    private WorkLocationAssignmentService $assignments;

    private User $ownerA;

    private User $ownerB;

    private User $viewOnlyUser;

    private User $updateUser;

    private User $noPermissionsUser;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Zaštita stvarne aplikacijske baze.
         */
        if (
            ! app()->environment('testing')
            || config('database.default') !== 'sqlite'
            || config('database.connections.sqlite.database') !== ':memory:'
            || filled(config('database.connections.sqlite.url'))
            || DB::connection()->getDriverName() !== 'sqlite'
        ) {
            throw new RuntimeException(
                'Unsafe test database configuration.'
            );
        }

        $database = collect(
            DB::select('PRAGMA database_list')
        )->firstWhere('name', 'main');

        if (
            ! $database
            || $database->file !== ''
        ) {
            throw new RuntimeException(
                'In-memory SQLite database is required.'
            );
        }

        DB::statement(
            'PRAGMA foreign_keys = ON'
        );

        Storage::fake('public');
        Storage::fake('local');

        $this->service = app(
            InspectionHistoryService::class
        );

        $this->assignments = app(
            WorkLocationAssignmentService::class
        );

        $this->createSupportingTables();

        $this->runTestMigrations();

        $this->ownerA = $this->createUser(
            1,
            'org_admin'
        );

        $this->ownerB = $this->createUser(
            2,
            'org_admin'
        );

        $this->viewOnlyUser = $this->createUser(
            3,
            'org_user',
            1,
            [
                'machines' => ['view'],
                'miscellaneous' => ['view'],
            ]
        );

        $this->updateUser = $this->createUser(
            4,
            'org_user',
            1,
            [
                'machines' => ['view', 'update'],
                'miscellaneous' => ['view', 'update'],
            ]
        );

        $this->noPermissionsUser = $this->createUser(
            5,
            'org_user',
            1,
            [
                'machines' => [],
                'miscellaneous' => [],
            ]
        );

        $this->superAdmin = $this->createUser(
            6,
            'super_admin'
        );

        $this->actingAs($this->ownerA);
    }

    /*
    |--------------------------------------------------------------------------
    | Testne tablice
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
                $table->unsignedBigInteger('parent_user_id')->nullable();
                $table->boolean('can_manage_subusers')->default(false);
                $table->json('quick_actions')->nullable();
                $table->json('module_permissions')->nullable();
                $table->unsignedBigInteger('storage_quota_mb')->nullable();

            /*
            * Prihvaćanje pravne dokumentacije.
            */
            $table->timestamp('accepted_terms_at')->nullable();
            $table->string('terms_version')->nullable();

            $table->timestamp('accepted_privacy_at')->nullable();
            $table->string('privacy_version')->nullable();

            $table->timestamp('cookies_accepted_at')->nullable();
            $table->string('cookies_version')->nullable();

            $table->timestamp('dpa_accepted_at')->nullable();
            $table->string('dpa_version')->nullable();

            $table->timestamp('security_accepted_at')->nullable();
            $table->string('security_version')->nullable();

            $table->timestamp('retention_accepted_at')->nullable();
            $table->string('retention_version')->nullable();

            $table->timestamp('legal_consent_withdrawn_at')->nullable();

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

        /*
         * Tablice svih modula povezanih
         * s lokacijama i radilištima.
         */
        foreach ($this->assignments->types() as $type) {
            $definition =
                $this->assignments->definition($type);

            $modelClass = $definition['model'];

            $tableName =
                (new $modelClass())->getTable();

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
                    $type,
                    $titleColumn,
                    $usesSoftDeletes
                ): void {
                    $table->id();

                    $table->foreignId('user_id')
                        ->constrained('users');

                    $table->string($titleColumn);

                    if (
                        in_array(
                            $type,
                            [
                                'machines',
                                'miscellaneous',
                                'employees',
                                'fires',
                            ],
                            true
                        )
                    ) {
                        $table->json('pdf')->nullable();
                    }

                    if ($type === 'machines') {
                        $table->string('manufacturer')->nullable();
                        $table->string('factory_number')->nullable();
                        $table->string('inventory_number')->nullable();
                        $table->string('location')->nullable();
                        $table->string('examined_by')->nullable();
                    }

                    if ($type === 'miscellaneous') {
                        $table->unsignedBigInteger('category_id')->nullable();
                        $table->string('examiner', 256)->nullable();
                    }

                    if (
                        in_array(
                            $type,
                            ['machines', 'miscellaneous'],
                            true
                        )
                    ) {
                        $table->date('examination_valid_from')->nullable();
                        $table->date('examination_valid_until')->nullable();
                        $table->string('report_number')->nullable();
                        $table->text('remark')->nullable();
                    }

                    if ($type === 'fires') {
                        $table->string('serial_label_number')->nullable();
                        $table->string('place')->nullable();
                    }

                    if ($type === 'chemicals') {
                        $table->json('attachments')->nullable();
                    }

                    if ($type === 'documentation') {
                        $table->json('prilozi')->nullable();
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
     * Izvršavanje stvarnih migracija
     * isključivo u testnoj SQLite bazi.
     */
    private function runTestMigrations(): void
    {
        $migrations = [
            '2026_12_08_170000_create_work_locations_table.php',
            '2026_12_08_200000_create_work_location_assignments_tables.php',
            '2026_12_08_213000_create_remaining_work_location_assignments_tables.php',
            '2026_12_30_170000_create_inspection_histories_table.php',
        ];

        foreach ($migrations as $filename) {
            $migration = require database_path(
                'migrations/' . $filename
            );

            $migration->up();
        }

        /*
         * Minimalna dopuna testne strukture
         * potrebna za StorageQuotaService.
         */
        if (
            ! Schema::hasColumn(
                'work_locations',
                'attachments'
            )
        ) {
            Schema::table(
                'work_locations',
                function (Blueprint $table): void {
                    $table->json('attachments')->nullable();
                }
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Testni korisnici i zapisi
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
            'name' => 'Inspection test user ' . $id,
            'email' => 'inspection-test-' . $id . '@example.test',
            'organization_name' =>
                'Test organization ' . ($parentId ?? $id),
            'role' => $role,
            'parent_user_id' => $parentId,
            'is_admin' => $role === 'super_admin',
            'is_active' => true,
            'account_status' => 'active',
            'storage_quota_mb' => 20480,
            /*
            * Testni korisnik prihvatio je aktualne
            * verzije pravne dokumentacije.
            */
            'accepted_terms_at' => now(),
            'terms_version' => config('legal.terms_version'),

            'accepted_privacy_at' => now(),
            'privacy_version' => config('legal.privacy_version'),

            'cookies_accepted_at' => now(),
            'cookies_version' => config('legal.cookies_version'),

            'dpa_accepted_at' => now(),
            'dpa_version' => config('legal.dpa_version'),

            'security_accepted_at' => now(),
            'security_version' => config('legal.security_version'),

            'retention_accepted_at' => now(),
            'retention_version' => config('legal.retention_version'),

            'legal_consent_withdrawn_at' => null,
            'quick_actions' => json_encode([
                'machines',
                'miscellaneous',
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

    private function createRecord(
        string $module,
        int $ownerId = 1,
        ?array $files = null
    ): Machine|Miscellaneous {
        $isMachine = $module === 'machines';

        $model = $isMachine
            ? Machine::class
            : Miscellaneous::class;

        $data = [
            'user_id' => $ownerId,
            'name' => 'Test ' . $module,
            'examination_valid_from' => '2025-01-10',
            'examination_valid_until' => '2026-01-10',
            'report_number' => 'OLD-2025',
            'remark' => 'Prethodna napomena',
            'pdf' => $files === null
                ? null
                : json_encode($files),
            'created_at' => now(),
            'updated_at' => now(),
        ];

        if ($isMachine) {
            $data['manufacturer'] = 'Test manufacturer';
            $data['factory_number'] = 'FACTORY-001';
            $data['inventory_number'] = 'INV-001';
            $data['location'] = 'Test location';
            $data['examined_by'] = 'Prethodni ispitivač';
        } else {
            $data['category_id'] = 7;
            $data['examiner'] = 'Prethodni ispitivač';
        }

        $id = DB::table(
            (new $model())->getTable()
        )->insertGetId($data);

        return $model::query()->findOrFail($id);
    }

    private function createLocation(): WorkLocation
    {
        $id = DB::table('work_locations')
            ->insertGetId([
                'user_id' => 1,
                'name' => 'Test location',
                'type' => WorkLocation::TYPE_SITE,
                'status' => WorkLocation::STATUS_ACTIVE,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        return WorkLocation::query()->findOrFail($id);
    }

    private function newData(
        array $overrides = []
    ): array {
        return array_replace([
            'examination_valid_from' => '2026-12-30',
            'examination_valid_until' => '2027-12-30',
            'examiner' => 'Novi ispitivač',
            'report_number' => 'NEW-2026',
            'remark' => 'Nova napomena',
        ], $overrides);
    }

    private function pdf(
        string $content,
        string $name = 'Zapisnik.pdf'
    ): UploadedFile {
        return UploadedFile::fake()
            ->createWithContent(
                $name,
                $content
            );
    }

    private function renew(
        Machine|Miscellaneous $record,
        array $data
    ): InspectionHistory {
        return $this->service->renew(
            $record,
            $data,
            $this->service->versionFor($record)
        );
    }

    public static function modules(): array
    {
        return [
            'radna oprema' => ['machines'],
            'ostala ispitivanja' => ['miscellaneous'],
        ];
    }

    public static function attachmentCases(): array
    {
        $cases = [];

        foreach (
            ['machines', 'miscellaneous']
            as $module
        ) {
            foreach ([false, true] as $previous) {
                foreach ([false, true] as $new) {
                    $key =
                        $module
                        . '-previous-'
                        . (int) $previous
                        . '-new-'
                        . (int) $new;

                    $cases[$key] = [
                        $module,
                        $previous,
                        $new,
                    ];
                }
            }
        }

        return $cases;
    }

    /*
    |--------------------------------------------------------------------------
    | Sve kombinacije spremanja priloga
    |--------------------------------------------------------------------------
    */

    #[DataProvider('attachmentCases')]
    public function test_renewal_supports_all_attachment_combinations(
        string $module,
        bool $hasPreviousFile,
        bool $hasNewFile
    ): void {
        $oldPath = 'pdfs/Zapisnik.pdf';

        $oldContent = "%PDF-1.4\nPrevious report\n%%EOF";

        $newContent = "%PDF-1.4\nNew report\n%%EOF";

        if ($hasPreviousFile) {
            Storage::disk('public')->put(
                $oldPath,
                $oldContent
            );
        }

        $record = $this->createRecord(
            $module,
            1,
            $hasPreviousFile
                ? [$oldPath]
                : null
        );

        $recordId = $record->getKey();

        $data = $this->newData();

        if ($hasNewFile) {
            $data['pdf'] = [
                $this->pdf($newContent),
            ];
        } elseif ($module === 'miscellaneous') {
            $data['pdf'] = null;
        }

        $history = $this->renew(
            $record,
            $data
        );

        $record->refresh();

        $this->assertSame(
            $recordId,
            $record->getKey()
        );

        $this->assertSame(
            1,
            (int) $record->user_id
        );

        $this->assertSame(
            '2025-01-10',
            $history->examination_valid_from->toDateString()
        );

        $this->assertSame(
            '2026-01-10',
            $history->examination_valid_until->toDateString()
        );

        $this->assertSame(
            'Prethodni ispitivač',
            $history->examiner
        );

        $this->assertSame(
            'OLD-2025',
            $history->report_number
        );

        $this->assertSame(
            'Prethodna napomena',
            $history->remark
        );

        $this->assertSame(
            1,
            (int) $history->archived_by
        );

        $this->assertSame(
            '2026-12-30',
            $record->examination_valid_from->toDateString()
        );

        $this->assertSame(
            '2027-12-30',
            $record->examination_valid_until->toDateString()
        );

        $this->assertSame(
            'NEW-2026',
            $record->report_number
        );

        $this->assertSame(
            'Nova napomena',
            $record->remark
        );

        $examinerField =
            $module === 'machines'
                ? 'examined_by'
                : 'examiner';

        $this->assertSame(
            'Novi ispitivač',
            $record->{$examinerField}
        );

        if ($module === 'machines') {
            $this->assertSame(
                $recordId,
                (int) $history->machine_id
            );

            $this->assertNull(
                $history->miscellaneous_id
            );

            $this->assertSame(
                'INV-001',
                $record->inventory_number
            );

            $this->assertSame(
                'Test location',
                $record->location
            );
        } else {
            $this->assertSame(
                $recordId,
                (int) $history->miscellaneous_id
            );

            $this->assertNull(
                $history->machine_id
            );

            $this->assertSame(
                7,
                (int) $record->category_id
            );
        }

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );

        if ($hasPreviousFile) {
            $this->assertCount(
                1,
                $history->pdf
            );

            $archivedPath =
                $history->pdf[0];

            $this->assertTrue(
                InspectionHistoryAttachment::matchesRecord(
                    $archivedPath,
                    $record
                )
            );

            Storage::disk('local')
                ->assertExists($archivedPath);

            $this->assertSame(
                $oldContent,
                Storage::disk('local')->get(
                    $archivedPath
                )
            );

            /*
             * Izvorni javni prilog nije obrisan.
             */
            Storage::disk('public')
                ->assertExists($oldPath);

            $this->assertSame(
                $oldContent,
                Storage::disk('public')->get(
                    $oldPath
                )
            );
        } else {
            $this->assertSame(
                [],
                $history->pdf
            );
        }

        if ($hasNewFile) {
            $this->assertCount(
                1,
                $record->pdf
            );

            $newPath = $record->pdf[0];

            $this->assertNotSame(
                $oldPath,
                $newPath
            );

            $this->assertSame(
                'Zapisnik.pdf',
                basename($newPath)
            );

            Storage::disk('public')
                ->assertExists($newPath);

            $this->assertSame(
                $newContent,
                Storage::disk('public')->get(
                    $newPath
                )
            );
        } else {
            $this->assertSame(
                [],
                $record->pdf
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Višestruka ispitivanja i isti nazivi dokumenata
    |--------------------------------------------------------------------------
    */

    #[DataProvider('modules')]
    public function test_multiple_renewals_never_overwrite_previous_reports(
        string $module
    ): void {
        $record = $this->createRecord($module);

        $firstContent =
            "%PDF-1.4\nFirst report\n%%EOF";

        $secondContent =
            "%PDF-1.4\nSecond report\n%%EOF";

        $this->renew(
            $record,
            $this->newData([
                'pdf' => [
                    $this->pdf($firstContent),
                ],
            ])
        );

        $record->refresh();

        $firstPath = $record->pdf[0];

        $secondHistory = $this->renew(
            $record,
            $this->newData([
                'examination_valid_from' => '2027-12-30',
                'examination_valid_until' => '2028-12-30',
                'report_number' => 'NEW-2027',
                'pdf' => [
                    $this->pdf($secondContent),
                ],
            ])
        );

        $record->refresh();

        $secondPath = $record->pdf[0];

        $archivedPath = $secondHistory->pdf[0];

        $this->assertNotSame(
            $firstPath,
            $secondPath
        );

        $this->assertSame(
            $firstContent,
            Storage::disk('local')->get(
                $archivedPath
            )
        );

        $this->assertSame(
            $secondContent,
            Storage::disk('public')->get(
                $secondPath
            )
        );

        $this->assertSame(
            2,
            $record->inspectionHistories()->count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Tenant izolacija i ovlasti
    |--------------------------------------------------------------------------
    */

    #[DataProvider('modules')]
    public function test_foreign_and_unauthorized_users_cannot_renew(
        string $module
    ): void {
        $record = $this->createRecord($module);

        foreach ([
            $this->ownerB,
            $this->viewOnlyUser,
            $this->noPermissionsUser,
        ] as $user) {
            $this->actingAs($user);

            try {
                $this->renew(
                    $record,
                    $this->newData()
                );

                $this->fail(
                    'Unauthorized renewal was accepted.'
                );

            } catch (
                HttpExceptionInterface $exception
            ) {
                $this->assertSame(
                    403,
                    $exception->getStatusCode()
                );
            }
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );

        $this->assertSame(
            'OLD-2025',
            $record->fresh()->report_number
        );
    }

    #[DataProvider('modules')]
    public function test_authorized_subuser_can_renew_without_create_permission(
        string $module
    ): void {
        $record = $this->createRecord($module);

        $this->actingAs(
            $this->updateUser
        );

        $history = $this->renew(
            $record,
            $this->newData([
                'pdf' => [],
            ])
        );

        $this->assertSame(
            4,
            (int) $history->archived_by
        );

        $this->assertSame(
            1,
            (int) $record->fresh()->user_id
        );
    }

    #[DataProvider('modules')]
    public function test_history_visibility_respects_owner_and_permissions(
        string $module
    ): void {
        $record = $this->createRecord($module);

        $viewPage = $module === 'machines'
            ? ViewMachine::class
            : ViewMiscellaneous::class;

        $editPage = $module === 'machines'
            ? EditMachine::class
            : EditMiscellaneous::class;

        $this->actingAs($this->ownerA);

        $this->assertTrue(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $viewPage
            )
        );

        $this->assertFalse(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $editPage
            )
        );

        $this->actingAs(
            $this->viewOnlyUser
        );

        $this->assertTrue(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $viewPage
            )
        );

        $this->actingAs(
            $this->noPermissionsUser
        );

        $this->assertFalse(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $viewPage
            )
        );

        $this->actingAs($this->ownerB);

        $this->assertFalse(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $viewPage
            )
        );

        $this->actingAs($this->superAdmin);

        $this->assertTrue(
            InspectionHistoriesRelationManager::canViewForRecord(
                $record,
                $viewPage
            )
        );

        $this->assertTrue(
            (new InspectionHistoriesRelationManager())
                ->isReadOnly()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Validacija i zaštita od zastarjelih podataka
    |--------------------------------------------------------------------------
    */

    public function test_stale_record_version_is_rejected(): void
    {
        $record = $this->createRecord(
            'machines'
        );

        $version =
            $this->service->versionFor($record);

        DB::table('machines')
            ->where('id', $record->id)
            ->update([
                'report_number' => 'CHANGED',
            ]);

        try {
            $this->service->renew(
                $record,
                $this->newData(),
                $version
            );

            $this->fail(
                'Stale record version was accepted.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'examination_valid_from',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );

        $this->assertSame(
            'CHANGED',
            $record->fresh()->report_number
        );
    }

    public function test_invalid_date_range_is_rejected(): void
    {
        $record = $this->createRecord(
            'miscellaneous'
        );

        try {
            $this->renew(
                $record,
                $this->newData([
                    'examination_valid_until' => '2025-01-01',
                ])
            );

            $this->fail(
                'Invalid date range was accepted.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'examination_valid_until',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Rollback podataka i datoteka
    |--------------------------------------------------------------------------
    */

    public function test_missing_previous_file_rolls_back_partial_archive(): void
    {
        $existingPath = 'pdfs/Existing.pdf';

        $missingPath = 'pdfs/Missing.pdf';

        Storage::disk('public')->put(
            $existingPath,
            "%PDF-1.4\nPrevious report\n%%EOF"
        );

        $record = $this->createRecord(
            'machines',
            1,
            [
                $existingPath,
                $missingPath,
            ]
        );

        try {
            $this->renew(
                $record,
                $this->newData()
            );

            $this->fail(
                'Missing previous file was ignored.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'pdf',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles(
                'inspection-histories'
            )
        );

        $this->assertSame(
            'OLD-2025',
            $record->fresh()->report_number
        );

        Storage::disk('public')
            ->assertExists($existingPath);
    }

    public function test_database_failure_removes_new_and_archived_files(): void
    {
        $oldPath = 'pdfs/Original.pdf';

        $oldContent =
            "%PDF-1.4\nOriginal report\n%%EOF";

        Storage::disk('public')->put(
            $oldPath,
            $oldContent
        );

        $record = $this->createRecord(
            'machines',
            1,
            [$oldPath]
        );

        /*
         * Namjerno izazivamo grešku UPDATE naredbe
         * isključivo u izoliranoj testnoj bazi.
         */
        DB::unprepared(
            "CREATE TRIGGER inspection_test_fail_update
             BEFORE UPDATE ON machines
             BEGIN
                 SELECT RAISE(ABORT, 'Inspection test failure');
             END"
        );

        try {
            $this->renew(
                $record,
                $this->newData([
                    'pdf' => [
                        $this->pdf(
                            "%PDF-1.4\nNew report\n%%EOF"
                        ),
                    ],
                ])
            );

            $this->fail(
                'Database failure was not triggered.'
            );

        } catch (QueryException $exception) {
            $this->assertStringContainsString(
                'Inspection test failure',
                $exception->getMessage()
            );
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );

        $this->assertSame(
            [],
            Storage::disk('local')->allFiles(
                'inspection-histories'
            )
        );

        $this->assertSame(
            [],
            Storage::disk('public')->allFiles(
                'pdfs/inspection-renewals'
            )
        );

        $this->assertSame(
            $oldContent,
            Storage::disk('public')->get(
                $oldPath
            )
        );

        $this->assertSame(
            'OLD-2025',
            $record->fresh()->report_number
        );
    }

    /*
    |--------------------------------------------------------------------------
    | QR kodovi, lokacije i životni ciklus zapisa
    |--------------------------------------------------------------------------
    */

    #[DataProvider('modules')]
    public function test_renewal_preserves_qr_locations_and_deletion_lifecycle(
        string $module
    ): void {
        $oldPath = 'pdfs/Original.pdf';

        Storage::disk('public')->put(
            $oldPath,
            "%PDF-1.4\nOriginal report\n%%EOF"
        );

        $record = $this->createRecord(
            $module,
            1,
            [$oldPath]
        );

        $recordId = $record->getKey();

        $location = $this->createLocation();

        $this->assertSame(
            1,
            $this->assignments->assign(
                $location,
                $module,
                [$recordId]
            )
        );

        $definition =
            $this->assignments->definition(
                $module
            );

        $assignmentClass =
            $definition['assignment'];

        $assignment =
            $assignmentClass::query()
                ->where(
                    'work_location_id',
                    $location->id
                )
                ->open()
                ->firstOrFail();

        $qrId = DB::table('qr_codes')
            ->insertGetId([
                'type' => $module === 'machines'
                    ? 'machine'
                    : 'miscellaneous',
                'qrable_type' => $record::class,
                'qrable_id' => $recordId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        $history = $this->renew(
            $record,
            $this->newData()
        );

        $archivedPath = $history->pdf[0];

        $record->refresh();

        /*
         * Novo ispitivanje ne mijenja
         * QR kod ni aktivnu lokaciju.
         */
        $this->assertTrue(
            $assignment->fresh()->isOpen()
        );

        $this->assertDatabaseHas(
            'qr_codes',
            [
                'id' => $qrId,
                'qrable_id' => $recordId,
            ]
        );

        /*
         * SoftDelete zadržava povijest.
         */
        $record->delete();

        $this->assertTrue(
            $record->trashed()
        );

        $this->assertFalse(
            $assignment->fresh()->isOpen()
        );

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );

        Storage::disk('local')
            ->assertExists($archivedPath);

        /*
         * Vraćanje zapisa zadržava povijest.
         */
        $record->restore();

        $this->assertFalse(
            $record->trashed()
        );

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );

        Storage::disk('local')
            ->assertExists($archivedPath);

        /*
         * Trajno brisanje uklanja povijesni zapis
         * i njegov privatni prilog.
         */
        $record->delete();

        $record->forceDelete();

        $this->assertFalse(
            InspectionHistory::query()
                ->whereKey($history->id)
                ->exists()
        );

        Storage::disk('local')
            ->assertMissing($archivedPath);

        /*
         * Postojeća QR logika ostaje aktivna.
         */
        $this->assertDatabaseMissing(
            'qr_codes',
            ['id' => $qrId]
        );

        /*
         * Povijest dodjele lokacije ostaje.
         */
        $assignment->refresh();

        $this->assertSame(
            $recordId,
            (int) $assignment->{
                $definition['snapshot_key']
            }
        );

        $this->assertNull(
            $assignment->{
                $definition['foreign_key']
            }
        );

        /*
         * Stari javni prilog namjerno ne brišemo.
         */
        Storage::disk('public')
            ->assertExists($oldPath);
    }

    public function test_force_delete_rollback_preserves_history_and_files(): void
    {
        $oldPath = 'pdfs/Rollback.pdf';

        Storage::disk('public')->put(
            $oldPath,
            "%PDF-1.4\nRollback report\n%%EOF"
        );

        $record = $this->createRecord(
            'machines',
            1,
            [$oldPath]
        );

        $history = $this->renew(
            $record,
            $this->newData()
        );

        $archivedPath = $history->pdf[0];

        $record->refresh();

        $recordId = $record->id;

        DB::beginTransaction();

        try {
            $record->forceDelete();

            $this->assertFalse(
                InspectionHistory::query()
                    ->whereKey($history->id)
                    ->exists()
            );

            /*
             * Vanjska transakcija još nije završena.
             * Fizička datoteka ne smije biti obrisana.
             */
            Storage::disk('local')
                ->assertExists($archivedPath);

        } finally {
            DB::rollBack();
        }

        $this->assertTrue(
            Machine::withTrashed()
                ->whereKey($recordId)
                ->exists()
        );

        $this->assertTrue(
            InspectionHistory::query()
                ->whereKey($history->id)
                ->exists()
        );

        Storage::disk('local')
            ->assertExists($archivedPath);
    }

    /*
    |--------------------------------------------------------------------------
    | Storage kvota
    |--------------------------------------------------------------------------
    */

    public function test_storage_quota_counts_current_and_historical_attachments(): void
    {
        $oldPath = 'pdfs/Quota-old.pdf';

        $oldContent = str_pad(
            "%PDF-1.4\nOld report\n",
            1024 * 1024,
            'x'
        );

        $newContent = str_pad(
            "%PDF-1.4\nNew report\n",
            1024 * 1024,
            'y'
        );

        Storage::disk('public')->put(
            $oldPath,
            $oldContent
        );

        $record = $this->createRecord(
            'machines',
            1,
            [$oldPath]
        );

        $foreignPath = 'pdfs/Foreign-quota.pdf';

        Storage::disk('public')->put(
            $foreignPath,
            $oldContent
        );

        $this->createRecord(
            'miscellaneous',
            2,
            [$foreignPath]
        );

        $quota = app(
            StorageQuotaService::class
        );

        $this->assertEquals(
            1.0,
            $quota->usedMbForOwner(1)
        );

        $this->renew(
            $record,
            $this->newData([
                'pdf' => [
                    $this->pdf($newContent),
                ],
            ])
        );

        $this->assertEquals(
            2.0,
            $quota->usedMbForOwner(1)
        );

        $this->assertEquals(
            1.0,
            $quota->usedMbForOwner(2)
        );
    }

    public function test_quota_limit_does_not_prevent_renewal_without_new_files(): void
    {
        DB::table('users')
            ->where('id', 1)
            ->update([
                'storage_quota_mb' => 1,
            ]);

        $oldPath = 'pdfs/Quota-limit.pdf';

        Storage::disk('public')->put(
            $oldPath,
            str_pad(
                "%PDF-1.4\nOld report\n",
                1024 * 1024,
                'x'
            )
        );

        $record = $this->createRecord(
            'miscellaneous',
            1,
            [$oldPath]
        );

        try {
            $this->renew(
                $record,
                $this->newData([
                    'pdf' => [
                        $this->pdf(
                            "%PDF-1.4\nNew report\n%%EOF"
                        ),
                    ],
                ])
            );

            $this->fail(
                'Quota limit was exceeded.'
            );

        } catch (ValidationException $exception) {
            $this->assertArrayHasKey(
                'pdf',
                $exception->errors()
            );
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );

        /*
         * Bez novih priloga spremanje
         * mora biti dopušteno.
         */
        $history = $this->renew(
            $record,
            $this->newData([
                'pdf' => [],
            ])
        );

        $this->assertCount(
            1,
            $history->pdf
        );

        $this->assertSame(
            [],
            $record->fresh()->pdf
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Sigurnost povijesnih priloga
    |--------------------------------------------------------------------------
    */

    public function test_private_preview_rejects_foreign_users_and_unregistered_files(): void
    {
        $oldPath = 'pdfs/Preview.pdf';

        Storage::disk('public')->put(
            $oldPath,
            "%PDF-1.4\nPrivate report\n%%EOF"
        );

        $record = $this->createRecord(
            'machines',
            1,
            [$oldPath]
        );

        $history = $this->renew(
            $record,
            $this->newData()
        );

        $path = $history->pdf[0];

        $this->actingAs($this->ownerA);

        $url = SecureFilePreview::url(
            $path,
            30,
            'local'
        );

        $this->assertNotNull($url);

        $this->get($url)
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/pdf'
            );

        /*
         * Korisnik druge organizacije ne smije
         * koristiti postojećeg vlasničkog URL-a.
         */
        $this->actingAs($this->ownerB);

        $this->get($url)
            ->assertForbidden();

        /*
         * Ni pravilno potpisani URL druge
         * organizacije ne daje pravo pristupa.
         */
        $foreignSignedUrl = SecureFilePreview::url(
            $path,
            30,
            'local'
        );

        $this->assertNotNull(
            $foreignSignedUrl
        );

        $this->get($foreignSignedUrl)
            ->assertForbidden();

        /*
         * Korisnik iste organizacije bez
         * prava pregleda ne smije otvoriti prilog.
         */
        $this->actingAs(
            $this->noPermissionsUser
        );

        $this->get($url)
            ->assertForbidden();

        /*
         * Korisnik s pravom pregleda smije
         * otvoriti povijesni prilog.
         */
        $this->actingAs(
            $this->viewOnlyUser
        );

        $this->get($url)
            ->assertOk();

        /*
         * Fizički postojeći prilog koji nije
         * evidentiran u povijesti mora biti odbijen.
         */
        $this->actingAs($this->ownerA);

        $unregisteredPath =
            dirname($path)
            . '/Unregistered.pdf';

        Storage::disk('local')->put(
            $unregisteredPath,
            "%PDF-1.4\nUnregistered\n%%EOF"
        );

        $unregisteredUrl = SecureFilePreview::url(
            $unregisteredPath,
            30,
            'local'
        );

        $this->assertNotNull(
            $unregisteredUrl
        );

        $this->get($unregisteredUrl)
            ->assertForbidden();

        /*
         * Povijesni prilog ne može se
         * pregledavati preko public diska.
         */
        $wrongDiskUrl = SecureFilePreview::url(
            $path,
            30,
            'public'
        );

        $this->assertNotNull(
            $wrongDiskUrl
        );

        $this->get($wrongDiskUrl)
            ->assertForbidden();

        /*
         * Naknadna izmjena potpisanog URL-a.
         */
        $this->get(
            $url . '&tampered=1'
        )->assertForbidden();

        /*
         * Superadmin zadržava pravo pregleda.
         */
        $this->actingAs($this->superAdmin);

        $adminUrl = SecureFilePreview::url(
            $path,
            30,
            'local'
        );

        $this->assertNotNull(
            $adminUrl
        );

        /*
        * Superadmin bez potvrđene 2FA autentifikacije
        * ne smije pristupiti povijesnom prilogu.
        */
        $this->get($adminUrl)
            ->assertRedirect(
                route('email-2fa.verify')
            );

        /*
        * Simulacija uspješno potvrđene 2FA autentifikacije
        * isključivo unutar testne sesije.
        */
        $this->withSession([
            'email_2fa_user_id' =>
                $this->superAdmin->id,
        ])
            ->get($adminUrl)
            ->assertOk();
    }

    /*
    |--------------------------------------------------------------------------
    | Integritet matičnih veza
    |--------------------------------------------------------------------------
    */

    public function test_history_rejects_missing_or_multiple_parent_records(): void
    {
        $machine = $this->createRecord(
            'machines'
        );

        $miscellaneous = $this->createRecord(
            'miscellaneous'
        );

        foreach ([
            [
                'machine_id' => null,
                'miscellaneous_id' => null,
            ],
            [
                'machine_id' => $machine->id,
                'miscellaneous_id' => $miscellaneous->id,
            ],
        ] as $data) {
            try {
                InspectionHistory::query()
                    ->create($data);

                $this->fail(
                    'Invalid history parent was accepted.'
                );

            } catch (
                InvalidArgumentException $exception
            ) {
                $this->assertStringContainsString(
                    'točno jednom',
                    $exception->getMessage()
                );
            }
        }

        $this->assertSame(
            0,
            InspectionHistory::count()
        );
    }

    public function test_foreign_key_rejects_nonexistent_parent(): void
    {
        $this->expectException(
            QueryException::class
        );

        InspectionHistory::query()->create([
            'machine_id' => 999999,
            'miscellaneous_id' => null,
            'pdf' => [],
        ]);
    }

    public function test_history_survives_deletion_of_archiving_user(): void
    {
        $record = $this->createRecord(
            'machines'
        );

        $this->actingAs(
            $this->updateUser
        );

        $history = $this->renew(
            $record,
            $this->newData()
        );

        $this->assertSame(
            4,
            (int) $history->archived_by
        );

        /*
         * Izravna testna provjera FK SET NULL.
         */
        DB::table('users')
            ->where('id', 4)
            ->delete();

        $history->refresh();

        $this->assertNull(
            $history->archived_by
        );

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Jedinstvene putanje redovnog uploada
    |--------------------------------------------------------------------------
    */

    public function test_regular_uploads_have_unique_safe_paths(): void
    {
        $first = InspectionUploadFilename::make(
            'Zapisnik.pdf'
        );

        $second = InspectionUploadFilename::make(
            'Zapisnik.pdf'
        );

        $this->assertNotSame(
            $first,
            $second
        );

        $this->assertSame(
            'Zapisnik.pdf',
            basename($first)
        );

        $this->assertSame(
            'Zapisnik.pdf',
            basename($second)
        );

        $this->assertStringStartsWith(
            'inspection-uploads/',
            $first
        );
    }

        /*
    |--------------------------------------------------------------------------
    | Livewire i Filament integracijski testovi
    |--------------------------------------------------------------------------
    */

    private function prepareFilamentUi(): void
    {
        /*
         * Postavljanje stvarnog Filament panela
         * za testiranje Livewire komponenti.
         */
        \Filament\Facades\Filament::setCurrentPanel(
            \Filament\Facades\Filament::getPanel('admin')
        );

        /*
         * Minimalna testna tablica kategorija
         * potrebna za prikaz ostalih ispitivanja.
         */
        $categoryModel = new \App\Models\Category();

        $categoryTable = $categoryModel->getTable();

        if (! Schema::hasTable($categoryTable)) {
            $usesSoftDeletes = in_array(
                SoftDeletes::class,
                class_uses_recursive($categoryModel),
                true
            );

            Schema::create(
                $categoryTable,
                function (Blueprint $table) use (
                    $usesSoftDeletes
                ): void {
                    $table->id();

                    $table->foreignId('user_id')
                        ->constrained('users');

                    $table->string('name');

                    $table->timestamps();

                    if ($usesSoftDeletes) {
                        $table->softDeletes();
                    }
                }
            );
        }

        DB::table($categoryTable)->insert([
            'id' => 7,
            'user_id' => 1,
            'name' => 'Test kategorija ispitivanja',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function livewireCases(): array
    {
        return [
            'radna oprema bez priloga' => [
                'machines',
                false,
            ],

            'radna oprema s prilogom' => [
                'machines',
                true,
            ],

            'ostala ispitivanja bez priloga' => [
                'miscellaneous',
                false,
            ],

            'ostala ispitivanja s prilogom' => [
                'miscellaneous',
                true,
            ],
        ];
    }

    #[DataProvider('livewireCases')]
    public function test_livewire_renewal_action_saves_new_inspection(
        string $module,
        bool $hasNewFile
    ): void {
        $this->prepareFilamentUi();

        $oldPath = 'pdfs/Zapisnik.pdf';

        $oldContent =
            "%PDF-1.4\nPrevious report\n%%EOF";

        $newContent =
            "%PDF-1.4\nNew Livewire report\n%%EOF";

        Storage::disk('public')->put(
            $oldPath,
            $oldContent
        );

        $record = $this->createRecord(
            $module,
            1,
            [$oldPath]
        );

        $pageClass = $module === 'machines'
            ? ViewMachine::class
            : ViewMiscellaneous::class;

        $expectedVersion =
            $this->service->versionFor(
                $record
            );

        $data = $this->newData([
            'expected_version' =>
                $expectedVersion,

            'pdf' => $hasNewFile
                ? [
                    $this->pdf(
                        $newContent
                    ),
                ]
                : [],
        ]);

        /*
         * Testiramo stvarnu View stranicu,
         * otvaranje akcije i izvršavanje
         * Filament modalnog obrasca.
         */
        \Livewire\Livewire::test(
            $pageClass,
            [
                'record' => $record->getKey(),
            ]
        )
            ->assertOk()

            ->assertActionExists(
                'newInspection'
            )

            ->assertActionVisible(
                'newInspection'
            )

            ->mountAction(
                'newInspection'
            )

            ->assertSchemaStateSet([
                'expected_version' =>
                    $expectedVersion,

                'examiner' =>
                    'Prethodni ispitivač',
            ])

            ->fillForm(
                $data
            )

            ->callMountedAction()

            ->assertHasNoFormErrors()

            ->assertRedirect();

        /*
         * Provjera stvarno spremljenih podataka.
         */
        $record->refresh();

        $history = $record
            ->inspectionHistories()
            ->firstOrFail();

        $this->assertSame(
            'NEW-2026',
            $record->report_number
        );

        $this->assertSame(
            'OLD-2025',
            $history->report_number
        );

        $this->assertSame(
            '2027-12-30',
            $record
                ->examination_valid_until
                ->toDateString()
        );

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );

        /*
         * Prethodni prilog mora biti
         * arhiviran na privatnom disku.
         */
        $this->assertCount(
            1,
            $history->pdf
        );

        $archivedPath =
            $history->pdf[0];

        Storage::disk('local')
            ->assertExists(
                $archivedPath
            );

        $this->assertSame(
            $oldContent,
            Storage::disk('local')->get(
                $archivedPath
            )
        );

        if ($hasNewFile) {
            /*
             * Provjera stvarnog Livewire uploada.
             */
            $this->assertCount(
                1,
                $record->pdf
            );

            $newPath =
                $record->pdf[0];

            Storage::disk('public')
                ->assertExists(
                    $newPath
                );

            $this->assertSame(
                $newContent,
                Storage::disk('public')->get(
                    $newPath
                )
            );

            $this->assertNotSame(
                $oldPath,
                $newPath
            );

        } else {
            /*
             * Obrazac se mora moći spremiti
             * bez novih priloga.
             */
            $this->assertSame(
                [],
                $record->pdf
            );
        }
    }

    #[DataProvider('modules')]
    public function test_livewire_history_table_only_displays_related_records(
        string $module
    ): void {
        $this->prepareFilamentUi();

        $ownRecord = $this->createRecord(
            $module,
            1
        );

        $otherOwnRecord = $this->createRecord(
            $module,
            1
        );

        $foreignRecord = $this->createRecord(
            $module,
            2
        );

        $ownHistory = $this->renew(
            $ownRecord,
            $this->newData()
        );

        $otherOwnHistory = $this->renew(
            $otherOwnRecord,
            $this->newData()
        );

        $this->actingAs(
            $this->ownerB
        );

        $foreignHistory = $this->renew(
            $foreignRecord,
            $this->newData()
        );

        $this->actingAs(
            $this->ownerA
        );

        $pageClass = $module === 'machines'
            ? ViewMachine::class
            : ViewMiscellaneous::class;

        /*
         * Test stvarnog prikaza RelationManagera.
         */
        \Livewire\Livewire::withoutLazyLoading()
            ->test(
                InspectionHistoriesRelationManager::class,
                [
                    'ownerRecord' =>
                        $ownRecord->fresh(),

                    'pageClass' =>
                        $pageClass,
                ]
            )
            ->assertOk()

            ->assertCanSeeTableRecords([
                $ownHistory,
            ])

            ->assertCanNotSeeTableRecords([
                $otherOwnHistory,
                $foreignHistory,
            ]);
    }

    #[DataProvider('modules')]
    public function test_livewire_renewal_action_is_hidden_for_view_only_user(
        string $module
    ): void {
        $this->prepareFilamentUi();

        $record = $this->createRecord(
            $module,
            1
        );

        $this->actingAs(
            $this->viewOnlyUser
        );

        $pageClass = $module === 'machines'
            ? ViewMachine::class
            : ViewMiscellaneous::class;

        /*
         * Korisnik smije pregledavati zapis,
         * ali ne smije pokretati novo ispitivanje.
         */
        \Livewire\Livewire::test(
            $pageClass,
            [
                'record' =>
                    $record->getKey(),
            ]
        )
            ->assertOk()

            ->assertActionHidden(
                'newInspection'
            );

        $this->assertSame(
            0,
            InspectionHistory::count()
        );
    }
        /*
    |--------------------------------------------------------------------------
    | Ograničenja broja i ukupne veličine priloga
    |--------------------------------------------------------------------------
    */

    private function attachmentLimitPdf(
        int $bytes,
        string $name
    ): UploadedFile {
        $ending = "\n%%EOF";

        $content = str_pad(
            "%PDF-1.4\n",
            $bytes - strlen($ending),
            ' '
        ) . $ending;

        return $this->pdf($content, $name);
    }

    public static function attachmentLimitCases(): array
    {
        $cases = [];

        $mb = 1024 * 1024;

        foreach (self::modules() as $label => [$module]) {
            $cases[$label . ' - 10 priloga ukupno 50 MB'] = [
                $module,
                array_fill(0, 10, 5 * $mb),
                true,
            ];

            $cases[$label . ' - jedan prilog 50 MB'] = [
                $module,
                [50 * $mb],
                true,
            ];

            $cases[$label . ' - 11 priloga'] = [
                $module,
                array_fill(0, 11, 1024),
                false,
            ];

            $cases[$label . ' - ukupno vise od 50 MB'] = [
                $module,
                [25 * $mb, 25 * $mb + 1],
                false,
            ];
        }

        return $cases;
    }

    #[DataProvider('attachmentLimitCases')]
    public function test_attachment_limit_renewal_service(
        string $module,
        array $sizes,
        bool $allowed
    ): void {
        $record = $this->createRecord($module);

        $files = [];

        foreach ($sizes as $index => $size) {
            $files[] = $this->attachmentLimitPdf(
                $size,
                'Zapisnik-' . $index . '.pdf'
            );
        }

        try {
            $this->renew(
                $record,
                $this->newData([
                    'pdf' => $files,
                ])
            );
        } catch (ValidationException $exception) {
            $this->assertFalse($allowed);

            $this->assertArrayHasKey(
                'pdf',
                $exception->errors()
            );

            $this->assertSame(
                'OLD-2025',
                $record->fresh()->report_number
            );

            $this->assertSame(
                0,
                InspectionHistory::count()
            );

            $this->assertSame(
                [],
                Storage::disk('public')->allFiles()
            );

            $this->assertSame(
                [],
                Storage::disk('local')->allFiles(
                    'inspection-histories'
                )
            );

            return;
        }

        $this->assertTrue($allowed);

        $record->refresh();

        $this->assertSame(
            'NEW-2026',
            $record->report_number
        );

        $this->assertCount(
            count($sizes),
            $record->pdf
        );

        $totalBytes = 0;

        foreach ($record->pdf as $path) {
            Storage::disk('public')->assertExists($path);

            $totalBytes +=
                Storage::disk('public')->size($path);
        }

        $this->assertSame(
            array_sum($sizes),
            $totalBytes
        );

        $this->assertSame(
            1,
            $record->inspectionHistories()->count()
        );
    }

    #[DataProvider('attachmentLimitCases')]
    public function test_attachment_limit_create_form(
        string $module,
        array $sizes,
        bool $allowed
    ): void {
        $this->prepareFilamentUi();

        $isMachine = $module === 'machines';

        $pageClass = $isMachine
            ? \App\Filament\Resources\Machines\Pages\CreateMachine::class
            : \App\Filament\Resources\Miscellaneouses\Pages\CreateMiscellaneous::class;

        $model = $isMachine
            ? Machine::class
            : Miscellaneous::class;

        $files = [];

        foreach ($sizes as $index => $size) {
            $files[] = $this->attachmentLimitPdf(
                $size,
                'Prilog-' . $index . '.pdf'
            );
        }

        $data = [
            'name' => 'Test ogranicenja priloga',
            'examination_valid_from' => '2026-12-30',
            'examination_valid_until' => '2027-12-30',
            'pdf' => $files,
        ];

        if ($isMachine) {
            $data['location'] = 'Test lokacija';
        } else {
            $data['category_id'] = 7;
        }

        $component = \Livewire\Livewire::test(
            $pageClass
        )
            ->assertOk()
            ->fillForm($data)
            ->call('create');

        if (! $allowed) {
            $component->assertHasFormErrors([
                'pdf',
            ]);

            $this->assertSame(
                0,
                $model::query()->count()
            );

            $this->assertSame(
                [],
                Storage::disk('public')->allFiles()
            );

            return;
        }

        $component
            ->assertHasNoFormErrors()
            ->assertRedirect();

        $record = $model::query()->firstOrFail();

        $this->assertCount(
            count($sizes),
            $record->pdf
        );

        $totalBytes = 0;

        foreach ($record->pdf as $path) {
            Storage::disk('public')->assertExists($path);

            $totalBytes +=
                Storage::disk('public')->size($path);
        }

        $this->assertSame(
            array_sum($sizes),
            $totalBytes
        );
    }

    public static function attachmentLimitEditCases(): array
    {
        $cases = [];

        foreach (self::modules() as $label => [$module]) {
            $cases[$label . ' - 40 MB plus 10 MB'] = [
                $module,
                true,
            ];

            $cases[$label . ' - 40 MB plus 11 MB'] = [
                $module,
                false,
            ];
        }

        return $cases;
    }

    #[DataProvider('attachmentLimitEditCases')]
    public function test_attachment_limit_edit_counts_existing_and_new_files(
        string $module,
        bool $allowed
    ): void {
        $this->prepareFilamentUi();

        $mb = 1024 * 1024;

        $existingPath = 'pdfs/Postojeci-zapisnik.pdf';

        $ending = "\n%%EOF";

        Storage::disk('public')->put(
            $existingPath,
            str_pad(
                "%PDF-1.4\n",
                40 * $mb - strlen($ending),
                ' '
            ) . $ending
        );

        $record = $this->createRecord(
            $module,
            1,
            [$existingPath]
        );

        $pageClass = $module === 'machines'
            ? EditMachine::class
            : EditMiscellaneous::class;

        $newFile = $this->attachmentLimitPdf(
            ($allowed ? 10 : 11) * $mb,
            'Novi-zapisnik.pdf'
        );

        $component = \Livewire\Livewire::test(
            $pageClass,
            [
                'record' => $record->getKey(),
            ]
        )
            ->assertOk()
            ->fillForm([
                'report_number' => 'EDIT-LIMIT',
                'pdf' => [
                    $existingPath,
                    $newFile,
                ],
            ])
            ->call('save');

        $record->refresh();

        if (! $allowed) {
            $component->assertHasFormErrors([
                'pdf',
            ]);

            $this->assertSame(
                'OLD-2025',
                $record->report_number
            );

            $this->assertSame(
                [$existingPath],
                $record->pdf
            );

            Storage::disk('public')->assertExists(
                $existingPath
            );

            $this->assertCount(
                1,
                Storage::disk('public')->allFiles()
            );

            return;
        }

        $component->assertHasNoFormErrors();

        $this->assertSame(
            'EDIT-LIMIT',
            $record->report_number
        );

        $this->assertCount(
            2,
            $record->pdf
        );

        $this->assertContains(
            $existingPath,
            $record->pdf
        );

        $totalBytes = 0;

        foreach ($record->pdf as $path) {
            Storage::disk('public')->assertExists($path);

            $totalBytes +=
                Storage::disk('public')->size($path);
        }

        $this->assertSame(
            50 * $mb,
            $totalBytes
        );

        $this->assertSame(
            0,
            InspectionHistory::count()
        );
    }
}