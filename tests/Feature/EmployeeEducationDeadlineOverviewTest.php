<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Filament\Resources\Employees\Tables\EmployeesTable;
use App\Models\Employee;
use App\Models\EmployeeCertificate;
use App\Support\EmployeeEducationDeadlines;
use App\Support\ExpiryBadge;
use Carbon\Carbon;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Tests\TestCase;

class EmployeeEducationDeadlineOverviewTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 12:00:00');
        \Illuminate\Support\Carbon::setTestNow('2026-12-30 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
        parent::tearDown();
    }

    private function employee(array $attributes, array $certificates = []): Employee
    {
        $employee = new Employee();
        $employee->forceFill(['id' => 1] + $attributes);
        $employee->setRelation('certificates', new Collection(array_map(
            fn (array $data): EmployeeCertificate => new EmployeeCertificate($data),
            $certificates,
        )));

        return $employee;
    }

    public function test_expired_view_includes_only_expired_education_obligations(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-10-30',
            'toxicology_valid_until' => '2026-12-28',
            'handling_flammable_materials_valid_until' => '2026-12-30',
            'employers_authorization_valid_until' => '2027-02-01',
            'medical_examination_valid_until' => '2026-12-01',
            'first_aid_valid_until' => '2026-12-01',
        ], [
            ['title' => 'Viličar', 'valid_until' => '2026-12-29'],
            ['title' => 'Uskoro', 'valid_until' => '2027-01-29'],
            ['title' => 'Važeći', 'valid_until' => '2027-01-30'],
            ['title' => 'Bez roka', 'valid_until' => null],
        ]);

        $rows = EmployeeEducationDeadlines::forEmployee($employee, 'certificates_expired');

        $this->assertSame([
            'Zaštita od požara', 'Toksikologija', 'Viličar', 'ZNR – Rad na siguran način',
        ], array_column($rows, 'title'));
        $this->assertSame([
            '2026-11-29', '2026-12-28', '2026-12-29', '2026-12-29',
        ], array_column($rows, 'date'));
        $this->assertSame(['danger', 'danger', 'danger', 'danger'], array_column($rows, 'color'));
        $this->assertSame($employee->fireProtectionTrainingBadgeIcon(), $rows[0]['icon']);
        $this->assertSame($employee->fireProtectionTrainingTooltip(), $rows[0]['tooltip']);
        $this->assertSame(ExpiryBadge::icon('2026-12-29'), $rows[3]['icon']);
        $this->assertSame('Rok: 29.12.2026.', $rows[3]['label']);
    }

    public function test_expiring_view_includes_today_and_day_thirty_but_not_expired_or_day_thirty_one(): void
    {
        $employee = $this->employee([
            'employeed_at' => '2026-11-30',
            'toxicology_valid_until' => '2026-12-29',
            'handling_flammable_materials_valid_until' => '2026-12-30',
            'employers_authorization_valid_until' => '2027-01-30',
        ], [
            ['title' => 'Rok 30. dan', 'valid_until' => '2027-01-29'],
            ['title' => 'Rok 31. dan', 'valid_until' => '2027-01-30'],
            ['title' => 'Bez roka', 'valid_until' => null],
        ]);

        $rows = EmployeeEducationDeadlines::forEmployee($employee, 'certificates_expiring');
        $this->assertCount(4, $rows);
        $this->assertSame(['warning'], array_values(array_unique(array_column($rows, 'color'))));
        $this->assertSame(['2026-12-30', '2026-12-30', '2027-01-29', '2027-01-29'], array_column($rows, 'date'));
        $this->assertContains('ZNR – Rad na siguran način', array_column($rows, 'title'));
        $this->assertContains('Rok 30. dan', array_column($rows, 'title'));
        $this->assertNotContains('Rok 31. dan', array_column($rows, 'title'));
    }

    public function test_completed_and_missing_employment_dates_do_not_create_false_obligations(): void
    {
        $completed = $this->employee([
            'employeed_at' => '2020-01-01',
            'occupational_safety_valid_from' => '2020-01-02',
            'fire_protection_valid_from' => '2020-01-02',
        ]);
        $missing = $this->employee([]);

        foreach (['certificates_expired', 'certificates_expiring', 'medical_expired', null] as $view) {
            $this->assertSame([], EmployeeEducationDeadlines::forEmployee($completed, $view));
            $this->assertSame([], EmployeeEducationDeadlines::forEmployee($missing, $view));
        }
    }

    public function test_special_view_hides_unrelated_columns_without_changing_user_preferences(): void
    {
        $page = new ListEmployees();
        $columns = [
            ['type' => 'column', 'name' => 'name', 'isToggled' => false],
            ['type' => 'column', 'name' => 'workplace', 'isToggled' => false],
            ['type' => 'column', 'name' => 'organization_unit', 'isToggled' => false],
            ['type' => 'column', 'name' => 'occupational_safety_valid_from', 'isToggled' => true],
            ['type' => 'column', 'name' => 'medical_examination_valid_until', 'isToggled' => true],
        ];
        $page->tableColumns = $columns;
        $page->tableFilters = null;

        foreach (['certificates_expired', 'certificates_expiring'] as $view) {
            $page->educationDeadlineView = $view;
            $this->assertSame($view, $page->getEducationDeadlineView());
            $this->assertFalse($page->isTableColumnToggledHidden('name'));
            $this->assertFalse($page->isTableColumnToggledHidden('workplace'));
            $this->assertFalse($page->isTableColumnToggledHidden('organization_unit'));
            $this->assertFalse($page->isTableColumnToggledHidden('education_deadline_summary'));
            $this->assertTrue($page->isTableColumnToggledHidden('occupational_safety_valid_from'));
            $this->assertTrue($page->isTableColumnToggledHidden('medical_examination_valid_until'));
            $this->assertSame($columns, $page->tableColumns);
        }

        $page->educationDeadlineView = null;
        $this->assertTrue($page->isTableColumnToggledHidden('workplace'));
        $this->assertFalse($page->isTableColumnToggledHidden('medical_examination_valid_until'));
        $this->assertSame($columns, $page->tableColumns);
    }

    public function test_actual_filament_summary_column_is_only_visible_in_education_dashboard_views(): void
    {
        $employee = $this->employee([], [
            ['title' => 'Isteklo', 'valid_until' => '2026-12-29'],
            ['title' => 'Uskoro', 'valid_until' => '2027-01-29'],
        ]);

        foreach ([null, 'medical_expired', 'certificates_expired', 'certificates_expiring'] as $view) {
            $page = new ListEmployees();
            $page->educationDeadlineView = $view;
            $table = EmployeesTable::configure(Table::make($page));
            (new \ReflectionProperty($page, 'table'))->setValue($page, $table);
            $column = $table->getColumn('education_deadline_summary');
            $this->assertInstanceOf(ViewColumn::class, $column);

            if ($page->getEducationDeadlineView() === null) {
                $this->assertTrue($column->isHidden());
                continue;
            }

            $this->assertFalse($column->isHidden());
            $column->record($employee);
            $this->assertSame(
                [$view === 'certificates_expired' ? 'Isteklo' : 'Uskoro'],
                array_column($column->getState(), 'title')
            );
        }
    }

    public function test_pdf_uses_the_same_filtered_education_deadlines(): void
    {
        $employee = $this->employee([
            'name' => 'Testni zaposlenik',
            'workplace' => 'Testno radno mjesto',
            'organization_unit' => 'Testna jedinica',
            'medical_examination_valid_until' => '2025-01-01',
            'fire_protection_valid_from' => '2020-01-01',
            'toxicology_valid_until' => '2027-01-29',
        ], [
            ['title' => 'Istekla <edukacija>', 'valid_until' => '2026-12-29'],
            ['title' => 'Edukacija uskoro', 'valid_until' => '2026-12-30'],
            ['title' => 'Važeća edukacija', 'valid_until' => '2027-01-30'],
        ]);

        foreach (['certificates_expired', 'certificates_expiring'] as $view) {
            $html = view('pdf.employees', [
                'employees' => collect([$employee]),
                'columnKeys' => ['name', 'workplace', 'organization_unit', 'certificates'],
                'educationDeadlineView' => $view,
            ])->render();

            $this->assertStringContainsString('Testni zaposlenik', $html);
            $this->assertStringContainsString('Rokovi za rješavanje', $html);
            $this->assertStringNotContainsString('Liječnički (do)', $html);
            $this->assertStringNotContainsString('Važeća edukacija', $html);
            $this->assertStringNotContainsString('01.01.2020.', $html);

            if ($view === 'certificates_expired') {
                $this->assertStringContainsString('class="cert-item cert-expired">Istekla &lt;edukacija&gt; – 29.12.2026.', $html);
                $this->assertStringNotContainsString('Edukacija uskoro', $html);
                $this->assertStringNotContainsString('Toksikologija', $html);
            } else {
                $this->assertStringContainsString('class="cert-item cert-soon">Edukacija uskoro – 30.12.2026.', $html);
                $this->assertStringContainsString('Toksikologija – 29.01.2027.', $html);
                $this->assertStringNotContainsString('Istekla &lt;edukacija&gt;', $html);
            }
        }
    }

}
