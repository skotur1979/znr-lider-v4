<?php

namespace Tests\Feature;

use App\Filament\Resources\Employees\Pages\ListEmployees;
use App\Models\Employee;
use App\Support\EmployeePdfColumns;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class EmployeesPdfExportIntegrityTest extends TestCase
{
    public function test_pdf_columns_follow_visible_columns_and_active_filters(): void
    {
        $page = new ListEmployees();

        $names = [
            'name',
            'workplace',
            'organization_unit',
            'fire_protection_valid_from',
            'evacuation_valid_from',
            'pdf',
        ];

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'workplace',
            ],
            $names
        );

        $original = $page->tableColumns;

        $page->tableFilters = [
            'validity_status' => ['value' => 'fire_protection_expired'],
            'organization_unit' => ['value' => 'Proizvodnja'],
        ];

        $tableColumns = Table::make($page)
            ->columns(array_map(
                fn (string $name) => TextColumn::make($name)->toggleable(),
                $names
            ))
            ->getColumns();

        $selected = EmployeePdfColumns::selected(
            fn (string $name): bool =>
                isset($tableColumns[$name])
                && ! $tableColumns[$name]->isHidden()
                && ! $tableColumns[$name]->isToggledHidden()
        );

        $this->assertSame([
            'name',
            'workplace',
            'organization_unit',
            'fire_protection_valid_from',
        ], $selected);

        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertSame([
            'name',
            'workplace',
        ], EmployeePdfColumns::selected(
            fn (string $name): bool =>
                isset($tableColumns[$name])
                && ! $tableColumns[$name]->isHidden()
                && ! $tableColumns[$name]->isToggledHidden()
        ));

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_column_allowlist_and_paper_size(): void
    {
        $all = EmployeePdfColumns::selected(fn (): bool => true);

        $this->assertCount(17, $all);

        $this->assertSame(
            ['name', 'evacuation_valid_from'],
            EmployeePdfColumns::normalize([
                'evacuation_valid_from',
                'evacuation_valid_from',
                'user_id',
                'OIB',
            ])
        );

        $this->assertSame('a4', EmployeePdfColumns::paper(['name']));
        $this->assertSame('a4', EmployeePdfColumns::paper(array_slice($all, 0, 9)));
        $this->assertSame('a3', EmployeePdfColumns::paper($all));

        $columns = EmployeePdfColumns::columns($all);

        $this->assertCount(17, $columns);
        $this->assertEqualsWithDelta(
            97.0,
            array_sum(array_map(
                fn (array $column): float => (float) $column['width'],
                $columns
            )),
            0.001
        );

        $this->assertSame(
            'last_alcohol_test_result',
            $columns[14]['key']
        );
    }

    public function test_pdf_template_renders_selected_values_and_deadline_colors(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 29)->startOfDay());

        try {
            $employee = new Employee([
                'name' => 'Test <Zaposlenik>',
                'workplace' => 'NEVIDLJIVO-RADNO-MJESTO',
                'organization_unit' => 'NEVIDLJIVA-JEDINICA',
                'employeed_at' => '2026-11-01',
                'evacuation_valid_from' => '2020-03-15',
                'pdf' => ['private/privatni-dokument.pdf'],
            ]);

            $employee->setRelation('certificates', collect([
                (object) [
                    'title' => 'NEVIDLJIVA-EDUKACIJA',
                    'valid_until' => '2027-01-01',
                ],
            ]));

            $employee->setRelation('latestAlcoholTest', (object) [
                'test_date' => '2026-12-20',
                'result' => '0,7',
            ]);

            $html = view('pdf.employees', [
                'employees' => collect([$employee]),
                'columnKeys' => [
                    'occupational_safety_valid_from',
                    'fire_protection_valid_from',
                    'evacuation_valid_from',
                    'latestAlcoholTest.result',
                ],
            ])->render();

            $this->assertStringContainsString('Test &lt;Zaposlenik&gt;', $html);
            $this->assertStringContainsString('Zaštita od požara (od)', $html);
            $this->assertStringContainsString('Voditelj evakuacije (od)', $html);
            $this->assertStringContainsString('class="rok-expired">Rok: 01.12.2026.', $html);
            $this->assertStringContainsString('class="rok-soon">Rok: 31.12.2026.', $html);
            $this->assertStringContainsString('class="rok-valid">15.03.2020.', $html);
            $this->assertStringContainsString('class="rok-expired">0,7 ‰', $html);

            foreach ([
                'Radno mjesto',
                'Organizacijska jedinica',
                'Ostale edukacije',
                'Zadnje alkotestiranje',
                'NEVIDLJIVO-RADNO-MJESTO',
                'NEVIDLJIVA-JEDINICA',
                'NEVIDLJIVA-EDUKACIJA',
                'privatni-dokument.pdf',
            ] as $hidden) {
                $this->assertStringNotContainsString($hidden, $html);
            }
        } finally {
            $this->travelBack();
        }
    }

    public function test_full_pdf_handles_completed_missing_and_attachment_values(): void
    {
        $employee = new Employee([
            'name' => 'Test svih kolona',
            'fire_protection_valid_from' => '2000-10-26',
            'pdf' => ['private/attachment-one.pdf', 'private/attachment-two.pdf'],
        ]);

        $employee->setRelation('certificates', collect());
        $employee->setRelation('latestAlcoholTest', null);

        $columnKeys = EmployeePdfColumns::selected(fn (): bool => true);

        $html = view('pdf.employees', [
            'employees' => collect([$employee]),
            'columnKeys' => $columnKeys,
        ])->render();

        $this->assertStringContainsString('class="rok-valid">26.10.2000.', $html);
        $this->assertStringNotContainsString('Rok: —', $html);
        $this->assertStringContainsString('Prilozi', $html);
        $this->assertMatchesRegularExpression('/<td\b[^>]*>\s*2\s*<\/td>/u', $html);
        $this->assertStringNotContainsString('attachment-one.pdf', $html);
        $this->assertStringNotContainsString('attachment-two.pdf', $html);

        $pdf = Pdf::loadView('pdf.employees', [
            'employees' => collect([$employee]),
            'columnKeys' => $columnKeys,
        ])->setPaper(EmployeePdfColumns::paper($columnKeys), 'landscape');

        $this->assertStringStartsWith('%PDF-', $pdf->output());
    }
}
