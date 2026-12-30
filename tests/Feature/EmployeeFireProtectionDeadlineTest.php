<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\UserDeadlineReminderService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Collection;
use Tests\TestCase;

class EmployeeFireProtectionDeadlineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Zaštita stvarne baze podataka.
         * Test se smije izvršavati isključivo
         * nad SQLite bazom u memoriji.
         */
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
                'In-memory SQLite database is required.'
            );
        }

        Carbon::setTestNow(
            Carbon::parse('2026-12-29 12:00:00')
        );

        \Illuminate\Support\Carbon::setTestNow(
            Carbon::parse('2026-12-29 12:00:00')
        );

        Schema::create(
            'employees',
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('name');

                $table->date('employeed_at')
                    ->nullable();

                $table->date(
                    'occupational_safety_valid_from'
                )->nullable();

                $table->date(
                    'fire_protection_valid_from'
                )->nullable();
                $table->date('first_aid_valid_until')
                    ->nullable();

                $table->date('toxicology_valid_until')
                    ->nullable();

                $table->date(
                    'handling_flammable_materials_valid_until'
                )->nullable();

                $table->date(
                    'employers_authorization_valid_until'
                )->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        \Illuminate\Support\Carbon::setTestNow();

        parent::tearDown();
    }

    private function employee(
        array $attributes = []
    ): Employee {
        $id = DB::table('employees')->insertGetId(
            array_merge([
                'user_id' => 1,
                'name' => 'Test zaposlenik',
                'employeed_at' => '2026-11-29',
                'occupational_safety_valid_from' => null,
                'fire_protection_valid_from' => null,
                'created_at' => now(),
                'updated_at' => now(),
                'deleted_at' => null,
            ], $attributes)
        );

        return Employee::withTrashed()
            ->findOrFail($id);
    }

    public function test_fire_protection_deadline_is_thirty_days(): void
    {
        $employee = $this->employee();

        $this->assertSame(
            '29.12.2026.',
            $employee->fireProtectionTrainingDueLabel()
        );
    }

    public function test_existing_znr_deadline_remains_sixty_days(): void
    {
        $employee = $this->employee();

        $this->assertSame(
            '28.01.2027.',
            $employee->znrTrainingDueLabel()
        );
    }

    public function test_deadline_today_is_expiring_not_expired(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-11-29',
        ]);

        $this->assertTrue(
            $employee->isFireProtectionTrainingExpiring()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpired()
        );
    }

    public function test_deadline_yesterday_is_expired(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-11-28',
        ]);

        $this->assertTrue(
            $employee->isFireProtectionTrainingExpired()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpiring()
        );
    }

    public function test_thirty_day_warning_boundary_is_inclusive(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-12-29',
        ]);

        $this->assertTrue(
            $employee->isFireProtectionTrainingExpiring()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpired()
        );
    }

    public function test_deadline_beyond_thirty_days_is_not_expiring(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-12-30',
        ]);

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpired()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpiring()
        );
    }

    public function test_completed_training_has_no_deadline(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2020-01-01',
            'fire_protection_valid_from' => '2020-01-10',
        ]);

        $this->assertNull(
            $employee->fireProtectionTrainingDueDate()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpired()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpiring()
        );
    }

    public function test_missing_employment_date_does_not_create_false_deadline(): void
    {
        $employee = $this->employee([
            'employeed_at' => null,
        ]);

        $this->assertNull(
            $employee->fireProtectionTrainingDueDate()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpired()
        );

        $this->assertFalse(
            $employee->isFireProtectionTrainingExpiring()
        );
    }

    public function test_queries_exclude_completed_archived_and_foreign_employees(): void
    {
        $expired = $this->employee([
            'employeed_at' => '2026-11-28',
        ]);

        $expiring = $this->employee([
            'employeed_at' => '2026-11-29',
        ]);

        $this->employee([
            'employeed_at' => '2026-11-28',
            'fire_protection_valid_from' => '2026-12-01',
        ]);

        $this->employee([
            'employeed_at' => '2026-11-28',
            'deleted_at' => now(),
        ]);

        $this->employee([
            'employeed_at' => '2026-11-29',
            'deleted_at' => now(),
        ]);

        $this->employee([
            'user_id' => 2,
            'employeed_at' => '2026-11-28',
        ]);

        $this->employee([
            'user_id' => 2,
            'employeed_at' => '2026-11-29',
        ]);

        $this->employee([
            'employeed_at' => null,
        ]);

        $this->assertSame(
            [$expired->id],
            Employee::query()
                ->where('user_id', 1)
                ->fireProtectionTrainingExpired()
                ->pluck('id')
                ->all()
        );

        $this->assertSame(
            [$expiring->id],
            Employee::query()
                ->where('user_id', 1)
                ->fireProtectionTrainingExpiring()
                ->pluck('id')
                ->all()
        );
    }

    public function test_recording_training_removes_employee_from_expired_query(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-11-28',
        ]);

        $this->assertSame(
            1,
            Employee::query()
                ->where('user_id', 1)
                ->fireProtectionTrainingExpired()
                ->count()
        );

        DB::table('employees')
            ->where('id', $employee->id)
            ->update([
                'fire_protection_valid_from' => '2026-12-29',
            ]);

        $this->assertSame(
            0,
            Employee::query()
                ->where('user_id', 1)
                ->fireProtectionTrainingExpired()
                ->count()
        );

        $this->assertNotNull(
            $employee->fresh()->znrTrainingDueDate()
        );
    }

    public function test_fire_protection_reminders_follow_existing_schedule(): void
    {
        /*
         * Pristup samo novoj metodi za podsjetnike,
         * bez slanja stvarnih e-mailova.
         */
        $service = new class extends UserDeadlineReminderService {
            public function reminders(
                int $ownerId,
                int|string $type
            ): Collection {
                return $this->fireProtectionTraining(
                    $ownerId,
                    $this->targetDate($type)
                );
            }
        };

        $cases = [
            [30, '2026-12-29', '2027-01-28'],
            [14, '2026-12-13', '2027-01-12'],
            [7, '2026-12-06', '2027-01-05'],
            ['overdue', '2026-11-28', '2026-12-28'],
        ];

        foreach ($cases as [$type, $employment, $deadline]) {
            $name = 'Test podsjetnik ' . $type;

            $this->employee([
                'name' => $name,
                'employeed_at' => $employment,
            ]);

            $this->employee([
                'name' => 'Druga organizacija',
                'user_id' => 2,
                'employeed_at' => $employment,
            ]);

            $this->employee([
                'name' => 'Završeno osposobljavanje',
                'employeed_at' => $employment,
                'fire_protection_valid_from' => $employment,
            ]);

            $this->employee([
                'name' => 'Arhivirani zaposlenik',
                'employeed_at' => $employment,
                'deleted_at' => now(),
            ]);

            $items = $service->reminders(1, $type);

            $this->assertCount(1, $items);

            $this->assertSame(
                $name,
                $items->first()['name']
            );

            $this->assertSame(
                $deadline,
                $items->first()['deadline']->format('Y-m-d')
            );
        }
    }

        public function test_education_deadline_counters_are_consistent(): void
    {
        /*
         * Testni datum: 29.12.2026.
         *
         * Prva pomoć ne smije ulaziti u rokove.
         * Toksikologija, zapaljive tekućine i plinovi
         * te ovlaštenik ZNR moraju ulaziti.
         */

        $completed = [
            'employeed_at' => '2025-01-01',
            'occupational_safety_valid_from' => '2025-01-10',
            'fire_protection_valid_from' => '2025-01-10',
        ];

        $makeEmployee = fn (array $attributes = []) =>
            $this->employee(
                array_merge($completed, $attributes)
            );

        $employee = $makeEmployee([
            'first_aid_valid_until' => '2025-01-01',
            'toxicology_valid_until' => '2026-12-28',
            'handling_flammable_materials_valid_until' => '2026-12-29',
            'employers_authorization_valid_until' => '2027-01-28',
        ]);

        /*
         * Samo stari rok prve pomoći i rok izvan
         * razdoblja upozorenja od 30 dana.
         */
        $makeEmployee([
            'first_aid_valid_until' => '2026-12-30',
            'toxicology_valid_until' => '2027-01-29',
        ]);

        $makeEmployee([
            'first_aid_valid_until' => '2020-01-01',
        ]);

        /*
         * Strana organizacija.
         */
        $foreignEmployee = $makeEmployee([
            'user_id' => 2,
            'toxicology_valid_until' => '2026-12-28',
            'employers_authorization_valid_until' => '2026-12-30',
        ]);

        /*
         * Arhivirani zaposlenik.
         */
        $archivedEmployee = $makeEmployee([
            'deleted_at' => now(),
            'toxicology_valid_until' => '2026-12-28',
            'employers_authorization_valid_until' => '2026-12-30',
        ]);

        /*
         * Dvije istekle obveze:
         * ZNR i zaštita od požara.
         */
        $this->employee([
            'employeed_at' => '2026-10-29',
        ]);

        /*
         * Dvije obveze koje uskoro istječu:
         * ZNR i zaštita od požara.
         */
        $this->employee([
            'employeed_at' => '2026-11-29',
        ]);

        $today = Carbon::today();

        $soon = $today->copy()->addDays(30);

        $query = Employee::query()
            ->where('user_id', 1);

        /*
         * Zajednička metoda:
         * jedna istekla i dvije uskoro istječuće
         * edukacije s upisanim datumom isteka.
         */
        $this->assertSame(
            1,
            Employee::countDatedEducationDeadlines(
                $query,
                $today
            )
        );

        $this->assertSame(
            2,
            Employee::countDatedEducationDeadlines(
                $query,
                $today,
                $soon
            )
        );

        /*
         * Zajednička metoda ne smije promijeniti
         * postojeći organizacijski upit.
         */
        $this->assertSame(
            5,
            $query->count()
        );

        /*
         * Minimalne testne tablice za provjeru
         * stvarnih brojača nadzorne ploče.
         */
        Schema::create(
            'users',
            function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->string('email');
                $table->string('role');
                $table->boolean('is_admin')->default(false);
                $table->boolean('is_active')->default(true);
                $table->string('account_status')->default('active');

                $table->unsignedBigInteger('parent_user_id')
                    ->nullable();

                $table->timestamps();
                $table->softDeletes();
            }
        );

        DB::table('users')->insert([
            'id' => 1,
            'name' => 'Test organizacija',
            'email' => 'test@example.test',
            'role' => 'org_admin',
            'is_admin' => false,
        ]);

        $certificateTable = (
            new \App\Models\EmployeeCertificate()
        )->getTable();

        Schema::create(
            $certificateTable,
            function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('employee_id');
                $table->date('valid_until')->nullable();
                $table->timestamps();
                $table->softDeletes();
            }
        );

        DB::table($certificateTable)->insert([
            [
                'employee_id' => $employee->id,
                'valid_until' => '2026-12-28',
            ],
            [
                'employee_id' => $employee->id,
                'valid_until' => '2026-12-30',
            ],
            [
                'employee_id' => $foreignEmployee->id,
                'valid_until' => '2026-12-28',
            ],
            [
                'employee_id' => $archivedEmployee->id,
                'valid_until' => '2026-12-28',
            ],
        ]);

        $user = \App\Models\User::query()->findOrFail(1);

        \Illuminate\Support\Facades\Auth::setUser($user);

        /*
         * Status modula i gornji status sustava
         * moraju brojati iste obveze.
         */
        $widgets = [
            \App\Filament\Widgets\DashboardModulesStatusWidget::class
                => 'countEmployeeEducationDeadlines',

            \App\Filament\Widgets\TopSystemStatusBarWidget::class
                => 'countEmployeeCertificateDeadlines',
        ];

        foreach ($widgets as $widgetClass => $method) {
            $widget = new $widgetClass();

            $reflection = new \ReflectionMethod(
                $widgetClass,
                $method
            );

            $counts = $reflection->invoke(
                $widget,
                $today,
                $soon,
                $user
            );

            $this->assertTrue($counts['supported']);

            $this->assertSame(
                4,
                $counts['expired_count']
            );

            $this->assertSame(
                5,
                $counts['soon_count']
            );
        }

        /*
         * Treći brojač - pregled rokova.
         */
        $grid = new \App\Filament\Widgets\DashboardDeadlinesGrid();

        $expiredMethod = new \ReflectionMethod(
            $grid,
            'countCertificatesExpired'
        );

        $soonMethod = new \ReflectionMethod(
            $grid,
            'countCertificatesSoon'
        );

        $this->assertSame(
            4,
            $expiredMethod->invoke(
                $grid,
                $today
            )
        );

        $this->assertSame(
            5,
            $soonMethod->invoke(
                $grid,
                $today,
                $soon
            )
        );
    }

        public function test_znr_table_column_handles_missing_training_and_employment_dates(): void
    {
        $employee = $this->employee([
            'employeed_at' => null,
            'occupational_safety_valid_from' => null,
        ]);

        $page = new \App\Filament\Resources\Employees\Pages\ListEmployees();

        $table = \App\Filament\Resources\Employees\Tables\EmployeesTable::configure(
            \Filament\Tables\Table::make($page)
        );

        $tableProperty = new \ReflectionProperty(
            $page,
            'table'
        );

        $tableProperty->setValue($page, $table);

        $column = $table->getColumn(
            'occupational_safety_valid_from'
        );

        $this->assertInstanceOf(
            \Filament\Tables\Columns\TextColumn::class,
            $column
        );

        $column->record($employee);

        $state = $column->getState();

        $this->assertSame('—', $state);

        $this->assertNull(
            $column->getIcon($state)
        );

        $this->assertSame(
            'gray',
            $column->getColor($state)
        );

        $this->assertSame(
            'Rok nije definiran',
            $column->getTooltip()
        );
    }
}