<?php

namespace Tests\Feature;

use App\Filament\Resources\OntoRecords\Pages\ListOntoRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class OntoRecordsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListOntoRecords
    {
        $page = new ListOntoRecords();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'current_balance_kg',
            ],
            [
                'organization.company_name',
                'organizationLocation.name',
                'wasteType.waste_code',
                'wasteType.name',
                'year',
                'current_balance_kg',
                'entries_count',
                'is_closed',
                'opening_date',
                'closing_date',
                'deleted_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListOntoRecords $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_relationship_filters_temporarily_show_matching_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            'waste_organization_id' => ['organization.company_name'],
            'waste_organization_location_id' => ['organizationLocation.name'],
            'waste_type_id' => ['wasteType.waste_code', 'wasteType.name'],
        ] as $filter => $columns) {
            $page->tableFilters = [
                $filter => ['value' => '12'],
            ];

            $this->assertVisibleColumns($page, ['current_balance_kg', ...$columns]);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['current_balance_kg']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_year_filter_uses_custom_form_field_and_restores_original_selection(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([2026, '2027'] as $year) {
            $page->tableFilters = [
                'year' => ['year' => $year],
            ];

            $this->assertVisibleColumns($page, ['current_balance_kg', 'year']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['current_balance_kg']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_open_and_closed_filters_handle_zero_and_show_completion_date_only_for_closed(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['0', 0, false, '1', 1, true] as $value) {
            $page->tableFilters = [
                'is_closed' => ['value' => $value],
            ];

            $expected = ['current_balance_kg', 'is_closed'];

            if ((bool) (int) $value) {
                $expected[] = 'closing_date';
            }

            $this->assertVisibleColumns($page, $expected);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['current_balance_kg']);
        }

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_trashed_filter_shows_deactivation_date_for_included_or_only_deactivated_records(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['0', 0, false, '1', 1, true] as $value) {
            $page->tableFilters = [
                'trashed' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['current_balance_kg', 'deleted_at']);
            $this->assertSame($original, $page->tableColumns);
        }

        $page->tableFilters = [
            'trashed' => ['value' => null],
        ];

        $this->assertVisibleColumns($page, ['current_balance_kg']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'waste_organization_id' => ['value' => '12'],
            'waste_organization_location_id' => ['value' => '34'],
            'waste_type_id' => ['value' => '56'],
            'year' => ['year' => '2026'],
            'is_closed' => ['value' => '1'],
            'trashed' => ['value' => '1'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'current_balance_kg',
            'organization.company_name',
            'organizationLocation.name',
            'wasteType.waste_code',
            'wasteType.name',
            'year',
            'is_closed',
            'closing_date',
            'deleted_at',
        ]);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['waste_type_id'], $page->tableFilters['trashed']);
        $page->tableFilters['is_closed']['value'] = '0';

        $this->assertVisibleColumns($page, [
            'current_balance_kg',
            'organization.company_name',
            'organizationLocation.name',
            'wasteType.waste_code',
            'year',
            'is_closed',
        ]);

        $page->tableFilters = [
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['current_balance_kg', 'wasteType.waste_code']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_blank_unapplied_and_lock_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'waste_organization_id' => ['value' => '12'],
            'waste_organization_location_id' => ['value' => '34'],
            'waste_type_id' => ['value' => '56'],
            'year' => ['year' => '2026'],
            'is_closed' => ['value' => '1'],
            'trashed' => ['value' => '0'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'waste_organization_id' => ['value' => $value],
                'waste_organization_location_id' => ['value' => $value],
                'waste_type_id' => ['value' => $value],
                'year' => ['year' => $value],
                'is_closed' => ['value' => $value],
                'trashed' => ['value' => $value],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertVisibleColumns($page, ['current_balance_kg']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'waste_organization_id' => ['value' => '12'],
            'waste_type_id' => ['value' => '56'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('current_balance_kg')->toggleable(),
            TextColumn::make('organization.company_name')->toggleable()->hidden(),
            TextColumn::make('wasteType.waste_code')->toggleable(),
            TextColumn::make('wasteType.name')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('current_balance_kg', $visible);
        $this->assertContains('wasteType.waste_code', $visible);
        $this->assertContains('wasteType.name', $visible);
        $this->assertNotContains('organization.company_name', $visible);
    }
}
