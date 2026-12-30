<?php

namespace Tests\Feature;

use App\Filament\Resources\WasteTypes\Pages\ListWasteTypes;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WasteTypesFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWasteTypes
    {
        $page = new ListWasteTypes();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'name',
            ],
            [
                'waste_code',
                'name',
                'is_hazardous',
                'created_at',
                'deleted_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWasteTypes $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_both_boolean_filter_options_temporarily_show_matching_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['0', 0, false, '1', 1, true] as $value) {
            $page->tableFilters = [
                'is_hazardous' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['name', 'is_hazardous']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_archived_and_all_record_options_show_deactivation_date(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['active', 'trashed', 'all', null] as $status) {
            $page->tableFilters = [
                'status' => ['value' => $status],
            ];

            $expected = ['name'];

            if (in_array($status, ['trashed', 'all'], true)) {
                $expected[] = 'deleted_at';
            }

            $this->assertVisibleColumns($page, $expected);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();

        foreach ($page->tableColumns as &$definition) {
            if ($definition['name'] === 'is_hazardous') {
                $definition['isToggled'] = true;
            }
        }
        unset($definition);

        $original = $page->tableColumns;

        $page->tableFilters = [
            'is_hazardous' => ['value' => '0'],
            'status' => ['value' => 'all'],
        ];

        $this->assertVisibleColumns($page, ['name', 'is_hazardous', 'deleted_at']);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['is_hazardous']);

        $this->assertVisibleColumns($page, ['name', 'is_hazardous', 'deleted_at']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['name', 'is_hazardous']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_blank_and_unapplied_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'is_hazardous' => ['value' => '0'],
            'status' => ['value' => 'trashed'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'is_hazardous' => ['value' => $value],
                'status' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();
        $page->tableFilters = [
            'is_hazardous' => ['value' => '0'],
            'status' => ['value' => 'trashed'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('name')->toggleable(),
            IconColumn::make('is_hazardous')->boolean()->toggleable()->hidden(),
            TextColumn::make('deleted_at')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('name', $visible);
        $this->assertContains('deleted_at', $visible);
        $this->assertNotContains('is_hazardous', $visible);
    }
}
