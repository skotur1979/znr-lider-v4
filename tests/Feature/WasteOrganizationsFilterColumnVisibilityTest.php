<?php

namespace Tests\Feature;

use App\Filament\Resources\WasteOrganizations\Pages\ListWasteOrganizations;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WasteOrganizationsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWasteOrganizations
    {
        $page = new ListWasteOrganizations();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'company_name',
            ],
            [
                'company_name',
                'oib',
                'nkd_code',
                'contact_person',
                'registered_office',
                'locations_count',
                'is_active',
                'created_at',
                'deleted_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWasteOrganizations $page, array $expected): void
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
                'is_active' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['company_name', 'is_active']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['company_name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_archived_and_all_record_options_show_deactivation_date(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['active', 'trashed', 'all', null] as $status) {
            $page->tableFilters = [
                'record_status' => ['value' => $status],
            ];

            $expected = ['company_name'];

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
            if ($definition['name'] === 'is_active') {
                $definition['isToggled'] = true;
            }
        }
        unset($definition);

        $original = $page->tableColumns;

        $page->tableFilters = [
            'is_active' => ['value' => '0'],
            'record_status' => ['value' => 'all'],
        ];

        $this->assertVisibleColumns($page, ['company_name', 'is_active', 'deleted_at']);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['is_active']);

        $this->assertVisibleColumns($page, ['company_name', 'is_active', 'deleted_at']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['company_name', 'is_active']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_blank_and_unapplied_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'is_active' => ['value' => '0'],
            'record_status' => ['value' => 'trashed'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'is_active' => ['value' => $value],
                'record_status' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['company_name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();
        $page->tableFilters = [
            'is_active' => ['value' => '0'],
            'record_status' => ['value' => 'trashed'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('company_name')->toggleable(),
            IconColumn::make('is_active')->boolean()->toggleable()->hidden(),
            TextColumn::make('deleted_at')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('company_name', $visible);
        $this->assertContains('deleted_at', $visible);
        $this->assertNotContains('is_active', $visible);
    }
}
