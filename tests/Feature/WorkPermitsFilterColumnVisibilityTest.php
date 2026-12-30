<?php

namespace Tests\Feature;

use App\Filament\Resources\WorkPermits\Pages\ListWorkPermits;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WorkPermitsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWorkPermits
    {
        $page = new ListWorkPermits();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'permit_number',
            ],
            [
                'permit_number',
                'form_version_label',
                'issue_date',
                'work_types',
                'workLocation.name',
                'valid_from',
                'valid_until',
                'works_finished',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWorkPermits $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_location_filter_shows_only_linked_location_column_and_preserves_preferences(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $this->assertVisibleColumns($page, ['permit_number', 'workLocation.name']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['permit_number']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_unapplied_and_record_status_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'work_location_id' => ['value' => 7],
        ];

        foreach (['active', 'trashed', 'all'] as $status) {
            foreach ([null, ''] as $value) {
                $page->tableFilters = [
                    'work_location_id' => ['value' => $value],
                    'status' => ['value' => $status],
                ];

                $this->assertVisibleColumns($page, ['permit_number']);
                $this->assertSame($original, $page->tableColumns);
            }
        }
    }

    public function test_combined_location_and_record_status_filters_show_location_only(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['active', 'trashed', 'all'] as $status) {
            $page->tableFilters = [
                'work_location_id' => ['value' => 7],
                'status' => ['value' => $status],
            ];

            $this->assertVisibleColumns($page, ['permit_number', 'workLocation.name']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_user_selected_location_remains_visible_after_filter_is_removed(): void
    {
        $page = $this->page();
        $page->tableColumns[4]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $this->assertVisibleColumns($page, ['permit_number', 'workLocation.name']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['permit_number', 'workLocation.name']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_permission_hidden_location_column_remains_hidden_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('permit_number')->toggleable(),
            TextColumn::make('workLocation.name')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('permit_number', $visible);
        $this->assertNotContains('workLocation.name', $visible);
    }
}
