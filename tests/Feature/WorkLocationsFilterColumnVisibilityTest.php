<?php

namespace Tests\Feature;

use App\Filament\Resources\WorkLocations\Pages\ListWorkLocations;
use App\Models\WorkLocation;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WorkLocationsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWorkLocations
    {
        $page = new ListWorkLocations();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'code',
            ],
            [
                'code',
                'type',
                'city',
                'address',
                'responsible_name',
                'responsible_phone',
                'responsible_email',
                'start_date',
                'planned_end_date',
                'actual_end_date',
                'status',
                'archived_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWorkLocations $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_all_location_type_options_temporarily_show_type_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (array_keys(WorkLocation::typeOptions()) as $type) {
            $page->tableFilters = [
                'type' => ['value' => $type],
            ];

            $this->assertVisibleColumns($page, ['code', 'type']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['code']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_location_status_filter_shows_status_and_completion_date_when_completed(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (array_keys(WorkLocation::statusOptions()) as $status) {
            $page->tableFilters = [
                'status' => ['value' => $status],
            ];

            $expected = ['code', 'status'];

            if ($status === WorkLocation::STATUS_COMPLETED) {
                $expected[] = 'actual_end_date';
            }

            $this->assertVisibleColumns($page, $expected);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['code']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_overdue_and_archived_filters_show_relevant_dates_and_restore_selection(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'overdue' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['code', 'planned_end_date']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = [
            'archived' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['code', 'status', 'archived_at']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['code']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[8]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'type' => ['value' => WorkLocation::TYPE_CONSTRUCTION_SITE],
            'status' => ['value' => WorkLocation::STATUS_ACTIVE],
            'overdue' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['code', 'type', 'status', 'planned_end_date']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = [
            'type' => ['value' => WorkLocation::TYPE_CONSTRUCTION_SITE],
            'status' => ['value' => WorkLocation::STATUS_COMPLETED],
            'archived' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'code', 'type', 'status', 'planned_end_date', 'actual_end_date', 'archived_at',
        ]);

        unset($page->tableFilters['status']);

        $this->assertVisibleColumns($page, ['code', 'type', 'status', 'planned_end_date', 'archived_at']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['code', 'planned_end_date']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_and_unapplied_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'type' => ['value' => WorkLocation::TYPE_WORKSITE],
            'status' => ['value' => WorkLocation::STATUS_COMPLETED],
            'overdue' => ['isActive' => true],
            'archived' => ['isActive' => true],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'type' => ['value' => $value],
                'status' => ['value' => $value],
                'overdue' => ['isActive' => false],
                'archived' => ['isActive' => false],
            ];

            $this->assertVisibleColumns($page, ['code']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'type' => ['value' => WorkLocation::TYPE_WORKSITE],
            'overdue' => ['isActive' => true],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('name'),
            TextColumn::make('type')->toggleable()->hidden(),
            TextColumn::make('planned_end_date')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('name', $visible);
        $this->assertContains('planned_end_date', $visible);
        $this->assertNotContains('type', $visible);
    }
}
