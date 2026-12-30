<?php

namespace Tests\Feature;

use App\Filament\Resources\Observations\Pages\ListObservations;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class ObservationsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListObservations
    {
        $page = new ListObservations();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'item',
            ],
            [
                'item',
                'incident_date',
                'observation_type',
                'priority',
                'location',
                'workLocation.name',
                'responsible',
                'status',
                'target_date',
                'comments',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListObservations $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_each_select_filter_temporarily_shows_only_its_matching_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            ['work_location_id', 7, 'workLocation.name'],
            ['responsible', 'Odgovorna osoba', 'responsible'],
            ['status_action', 'In progress', 'status'],
            ['observation_type', 'Near Miss', 'observation_type'],
            ['priority', 'critical', 'priority'],
            ['year', '2026', 'incident_date'],
        ] as [$filter, $value, $column]) {
            $page->tableFilters = [
                $filter => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['item', $column]);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['item']);
        }
    }

    public function test_all_deadline_options_show_deadline_and_status(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['expired', 'expiring', 'today', 'without_deadline'] as $value) {
            $page->tableFilters = [
                'action_deadline' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['item', 'target_date', 'status']);
            $this->assertSame($original, $page->tableColumns);
        }

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['item']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_combined_filters_show_required_columns_and_preserve_preferences(): void
    {
        $page = $this->page();
        $page->tableColumns[1]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
            'status_action' => ['value' => 'Not started'],
            'action_deadline' => ['value' => 'expired'],
            'priority' => ['value' => 'critical'],
            'year' => ['value' => '2026'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'item', 'incident_date', 'workLocation.name', 'status', 'target_date', 'priority',
        ]);

        unset($page->tableFilters['action_deadline']);

        $this->assertVisibleColumns($page, [
            'item', 'incident_date', 'workLocation.name', 'status', 'priority',
        ]);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['item', 'incident_date']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_unapplied_and_record_state_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'work_location_id' => ['value' => 7],
            'action_deadline' => ['value' => 'expired'],
            'year' => ['value' => '2026'],
        ];

        $page->tableFilters = [
            'work_location_id' => ['value' => null],
            'responsible' => ['value' => ''],
            'action_deadline' => ['value' => ''],
            'year' => ['value' => null],
            'record_state' => ['value' => 'trashed'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['item']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_dashboard_overview_shows_deadline_and_status(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;
        $query = request()->query->all();

        try {
            foreach ([
                ['pregled' => 'isteklo'],
                ['pregled' => 'uskoro'],
                ['tableFilters' => ['pregled' => ['value' => 'isteklo']]],
                ['filters' => ['pregled' => ['value' => 'uskoro']]],
            ] as $parameters) {
                request()->query->replace($parameters);

                $this->assertVisibleColumns($page, ['item', 'target_date', 'status']);
                $this->assertSame($original, $page->tableColumns);
            }

            request()->query->replace(['pregled' => 'all']);

            $this->assertVisibleColumns($page, ['item']);
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_permission_hidden_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
            'action_deadline' => ['value' => 'expired'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('item')->toggleable(),
            TextColumn::make('workLocation.name')->toggleable()->hidden(),
            TextColumn::make('status')->toggleable(),
            TextColumn::make('target_date')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('item', $visible);
        $this->assertContains('status', $visible);
        $this->assertContains('target_date', $visible);
        $this->assertNotContains('workLocation.name', $visible);
    }
}
