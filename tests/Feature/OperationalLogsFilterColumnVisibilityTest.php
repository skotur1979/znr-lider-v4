<?php

namespace Tests\Feature;

use App\Filament\Resources\OperationalLogs\Pages\ListOperationalLogs;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class OperationalLogsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListOperationalLogs
    {
        $page = new ListOperationalLogs();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'items_preview',
            ],
            [
                'items_preview',
                'log_date',
                'items_count',
                'tasks_count',
                'created_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListOperationalLogs $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_each_date_bound_and_full_range_temporarily_show_date_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            ['from' => '2026-12-01', 'until' => null],
            ['from' => null, 'until' => '2026-12-31'],
            ['from' => '2026-12-01', 'until' => '2026-12-31'],
        ] as $range) {
            $page->tableFilters = [
                'log_date' => $range,
            ];

            $this->assertVisibleColumns($page, ['items_preview', 'log_date']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['items_preview']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_empty_unapplied_and_record_status_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'log_date' => [
                'from' => '2026-12-01',
                'until' => '2026-12-31',
            ],
        ];

        foreach (['active', 'trashed', 'all'] as $status) {
            foreach ([null, ''] as $value) {
                $page->tableFilters = [
                    'log_date' => ['from' => $value, 'until' => $value],
                    'record_state' => ['value' => $status],
                ];

                $this->assertVisibleColumns($page, ['items_preview']);
                $this->assertSame($original, $page->tableColumns);
            }
        }
    }

    public function test_date_filter_combined_with_record_status_shows_date_only(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['active', 'trashed', 'all'] as $status) {
            $page->tableFilters = [
                'log_date' => [
                    'from' => '2026-12-01',
                    'until' => '2026-12-31',
                ],
                'record_state' => ['value' => $status],
            ];

            $this->assertVisibleColumns($page, ['items_preview', 'log_date']);
            $this->assertSame($original, $page->tableColumns);

            unset($page->tableFilters['log_date']);

            $this->assertVisibleColumns($page, ['items_preview']);
        }

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_user_selected_date_column_stays_visible_after_filter_removal(): void
    {
        $page = $this->page();
        $page->tableColumns[1]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'log_date' => ['from' => '2026-12-01'],
        ];

        $this->assertVisibleColumns($page, ['items_preview', 'log_date']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['items_preview', 'log_date']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'log_date' => ['until' => '2026-12-31'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('items_preview')->toggleable(),
            TextColumn::make('log_date')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('items_preview', $visible);
        $this->assertNotContains('log_date', $visible);
    }
}
