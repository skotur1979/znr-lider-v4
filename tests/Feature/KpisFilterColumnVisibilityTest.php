<?php

namespace Tests\Feature;

use App\Filament\Resources\Kpis\Pages\ListKpis;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class KpisFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListKpis
    {
        $page = new ListKpis();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'name',
            ],
            [
                'name',
                'category',
                'unit',
                'effective_target',
                'calculation_type',
                'is_active',
                'show_on_dashboard',
                'latest_value',
                'current_status',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListKpis $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_all_category_filter_options_temporarily_show_category_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['ZNR', 'Okoliš', 'Energija', 'Kvaliteta', '5S', 'Ostalo'] as $category) {
            $page->tableFilters = [
                'category' => ['value' => $category],
            ];

            $this->assertVisibleColumns($page, ['name', 'category']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_all_calculation_types_temporarily_show_type_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['manual', 'automatic', 'formula'] as $type) {
            $page->tableFilters = [
                'calculation_type' => ['value' => $type],
            ];

            $this->assertVisibleColumns($page, ['name', 'calculation_type']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_both_columns_and_restore_original_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[1]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'category' => ['value' => 'ZNR'],
            'calculation_type' => ['value' => 'automatic'],
            'status' => ['value' => 'all'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['name', 'category', 'calculation_type']);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['category']);

        $this->assertVisibleColumns($page, ['name', 'category', 'calculation_type']);

        unset($page->tableFilters['calculation_type']);

        $this->assertVisibleColumns($page, ['name', 'category']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_record_archive_status_lock_and_unapplied_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'category' => ['value' => 'ZNR'],
            'calculation_type' => ['value' => 'formula'],
        ];

        foreach (['active', 'trashed', 'all', null] as $status) {
            foreach ([null, ''] as $value) {
                $page->tableFilters = [
                    'status' => ['value' => $status],
                    'category' => ['value' => $value],
                    'calculation_type' => ['value' => $value],
                    'zakljucaj_filtre' => ['isActive' => true],
                ];

                $this->assertVisibleColumns($page, ['name']);
                $this->assertSame($original, $page->tableColumns);
            }
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'category' => ['value' => 'ZNR'],
            'calculation_type' => ['value' => 'automatic'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('name')->toggleable(),
            TextColumn::make('category')->toggleable()->hidden(),
            TextColumn::make('calculation_type')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('name', $visible);
        $this->assertContains('calculation_type', $visible);
        $this->assertNotContains('category', $visible);
    }
}
