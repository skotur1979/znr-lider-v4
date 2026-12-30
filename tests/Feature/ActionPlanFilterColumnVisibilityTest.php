<?php

namespace Tests\Feature;

use App\Filament\Pages\ActionPlan;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class ActionPlanFilterColumnVisibilityTest extends TestCase
{
    private function page(): ActionPlan
    {
        $page = new ActionPlan();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'priority',
            ],
            [
                'location',
                'responsible',
                'assigned_user',
                'priority',
                'completed_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ActionPlan $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_each_applied_filter_temporarily_shows_only_its_related_column(): void
    {
        foreach ([
            ['responsible', ['value' => 'Voditelj'], 'responsible'],
            ['location', ['value' => 'Pogon'], 'location'],
            ['priority', ['value' => 'high'], 'priority'],
            ['mine', ['isActive' => true], 'assigned_user'],
            ['status', ['value' => 'closed'], 'completed_at'],
        ] as [$filter, $state, $column]) {
            $page = $this->page();

            // Za ovaj test korisnik je sakrio sve opcionalne kolone.
            foreach ($page->tableColumns as &$definition) {
                $definition['isToggled'] = false;
            }
            unset($definition);

            $original = $page->tableColumns;

            $page->tableFilters = [$filter => $state];

            $this->assertVisibleColumns($page, [$column]);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, []);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'responsible' => ['value' => 'Voditelj'],
            'location' => ['value' => 'Pogon'],
            'mine' => ['isActive' => true],
            'status' => ['value' => 'closed'],
            'priority' => ['value' => 'high'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'location', 'responsible', 'assigned_user', 'priority', 'completed_at',
        ]);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['location'], $page->tableFilters['responsible']);
        $page->tableFilters['status']['value'] = 'active';

        $this->assertVisibleColumns($page, ['assigned_user', 'priority']);

        $page->tableFilters = [
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['priority']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_unapplied_empty_and_unrelated_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'responsible' => ['value' => 'Voditelj'],
            'location' => ['value' => 'Pogon'],
            'priority' => ['value' => 'high'],
            'mine' => ['isActive' => true],
            'status' => ['value' => 'closed'],
        ];

        foreach (['active', 'open', 'in_progress', 'transferred', null] as $status) {
            $page->tableFilters = [
                'source' => ['value' => 'observations'],
                'deadline' => ['value' => 'overdue'],
                'status' => ['value' => $status],
                'responsible' => ['value' => ''],
                'location' => ['value' => null],
                'priority' => ['value' => null],
                'mine' => ['isActive' => false],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertVisibleColumns($page, ['priority']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_summary_status_switch_restores_previously_hidden_completion_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'closed'],
        ];

        $this->assertVisibleColumns($page, ['priority', 'completed_at']);

        foreach ([null, 'overdue', 'due_soon'] as $deadline) {
            $page->tableFilters = [
                'status' => ['value' => 'active'],
                'deadline' => ['value' => $deadline],
            ];

            $this->assertVisibleColumns($page, ['priority']);
        }

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();
        $page->tableFilters = [
            'location' => ['value' => 'Pogon'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('activity'),
            TextColumn::make('location')->toggleable()->hidden(),
            TextColumn::make('priority')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('activity', $visible);
        $this->assertContains('priority', $visible);
        $this->assertNotContains('location', $visible);
    }
}
