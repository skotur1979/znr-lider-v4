<?php

namespace Tests\Feature;

use App\Filament\Resources\Incidents\Pages\ListIncidents;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class IncidentsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListIncidents
    {
        $page = new ListIncidents();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'location',
            ],
            [
                'location',
                'workLocation.name',
                'type_of_incident',
                'date_occurred',
                'working_days_lost',
                'injured_body_part',
                'image_path',
                'other',
                'investigation_report',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListIncidents $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_matching_filter_shows_only_its_column_and_preserves_preferences(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            ['work_location_id', 7, 'workLocation.name'],
            ['type_of_incident', 'LTA', 'type_of_incident'],
            ['godina_filter', '2026', 'date_occurred'],
        ] as [$filter, $value, $column]) {
            $page->tableFilters = [
                $filter => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['location', $column]);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['location']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_applied_current_year_shows_date_but_all_years_and_empty_do_not(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([(string) now()->year, '2025', 2025] as $year) {
            $page->tableFilters = [
                'godina_filter' => ['value' => $year],
            ];

            $this->assertVisibleColumns($page, ['location', 'date_occurred']);
        }

        foreach (['all', null, ''] as $value) {
            $page->tableFilters = [
                'godina_filter' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['location']);
        }

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_combined_filters_show_required_columns_and_restore_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
            'type_of_incident' => ['value' => 'LTA'],
            'godina_filter' => ['value' => '2026'],
            'status' => ['value' => 'active'],
        ];

        $this->assertVisibleColumns($page, [
            'location', 'workLocation.name', 'type_of_incident', 'date_occurred',
        ]);

        unset($page->tableFilters['work_location_id']);

        $this->assertVisibleColumns($page, [
            'location', 'type_of_incident', 'date_occurred',
        ]);

        $page->tableFilters['godina_filter']['value'] = 'all';

        $this->assertVisibleColumns($page, ['location', 'type_of_incident']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['location', 'type_of_incident']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_unapplied_empty_and_record_status_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'work_location_id' => ['value' => 7],
            'type_of_incident' => ['value' => 'LTA'],
            'godina_filter' => ['value' => '2026'],
        ];

        foreach (['active', 'trashed', 'all'] as $status) {
            $page->tableFilters = [
                'work_location_id' => ['value' => null],
                'type_of_incident' => ['value' => ''],
                'godina_filter' => ['value' => 'all'],
                'status' => ['value' => $status],
            ];

            $this->assertVisibleColumns($page, ['location']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_permission_hidden_location_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
            'type_of_incident' => ['value' => 'LTA'],
            'godina_filter' => ['value' => '2026'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('location')->toggleable(),
            TextColumn::make('workLocation.name')->toggleable()->hidden(),
            TextColumn::make('type_of_incident')->toggleable(),
            TextColumn::make('date_occurred')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('location', $visible);
        $this->assertContains('type_of_incident', $visible);
        $this->assertContains('date_occurred', $visible);
        $this->assertNotContains('workLocation.name', $visible);
    }
}
