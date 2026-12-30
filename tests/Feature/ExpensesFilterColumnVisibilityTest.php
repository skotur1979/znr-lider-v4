<?php

namespace Tests\Feature;

use App\Filament\Resources\Expenses\Expenses\Pages\ListExpenses;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class ExpensesFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListExpenses
    {
        $page = new ListExpenses();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'naziv_troska',
            ],
            [
                'naziv_troska',
                'budget.godina',
                'category.name',
                'mjesec',
                'realizirano',
                'iznos',
                'dobavljac',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListExpenses $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_matching_select_filters_temporarily_show_their_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            ['mjesec', 'Siječanj', 'mjesec'],
            ['category_id', 7, 'category.name'],
            ['godina', (string) now('Europe/Zagreb')->year, 'budget.godina'],
        ] as [$filter, $value, $column]) {
            $page->tableFilters = [
                $filter => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['naziv_troska', $column]);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['naziv_troska']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_both_realized_options_including_zero_show_realized_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['1', '0', 1, 0, true, false] as $value) {
            $page->tableFilters = [
                'realizirano' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['naziv_troska', 'realizirano']);
            $this->assertSame($original, $page->tableColumns);
        }

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'realizirano' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['naziv_troska']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_required_columns_and_restore_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'mjesec' => ['value' => 'Siječanj'],
            'category_id' => ['value' => 7],
            'godina' => ['value' => '2026'],
            'realizirano' => ['value' => '0'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'naziv_troska', 'budget.godina', 'category.name', 'mjesec', 'realizirano',
        ]);

        unset($page->tableFilters['mjesec']);

        $this->assertVisibleColumns($page, [
            'naziv_troska', 'budget.godina', 'category.name', 'realizirano',
        ]);

        $page->tableFilters['godina']['value'] = null;

        $this->assertVisibleColumns($page, [
            'naziv_troska', 'category.name', 'realizirano',
        ]);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['naziv_troska', 'category.name']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_unapplied_and_lock_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'mjesec' => ['value' => 'Siječanj'],
            'category_id' => ['value' => 7],
            'godina' => ['value' => '2026'],
            'realizirano' => ['value' => '0'],
        ];

        $page->tableFilters = [
            'mjesec' => ['value' => ''],
            'category_id' => ['value' => null],
            'godina' => ['value' => null],
            'realizirano' => ['value' => ''],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['naziv_troska']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'category_id' => ['value' => 7],
            'godina' => ['value' => '2026'],
            'realizirano' => ['value' => '0'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('naziv_troska')->toggleable(),
            TextColumn::make('category.name')->toggleable()->hidden(),
            TextColumn::make('budget.godina')->toggleable(),
            IconColumn::make('realizirano')->boolean()->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('naziv_troska', $visible);
        $this->assertContains('budget.godina', $visible);
        $this->assertContains('realizirano', $visible);
        $this->assertNotContains('category.name', $visible);
    }
}
