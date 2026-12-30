<?php

namespace Tests\Feature;

use App\Filament\Resources\Machines\Pages\ListMachines;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class MachinesFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListMachines
    {
        $page = new ListMachines();

        $page->tableColumns = [
            [
                'type' => 'column',
                'name' => 'name',
                'isToggled' => true,
            ],
            [
                'type' => 'column',
                'name' => 'location',
                'isToggled' => false,
            ],
            [
                'type' => 'column',
                'name' => 'examination_valid_until',
                'isToggled' => false,
            ],
            [
                'type' => 'column',
                'name' => 'examination_valid_from',
                'isToggled' => false,
            ],
        ];

        return $page;
    }

    public function test_location_filter_temporarily_shows_location_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'location' => ['value' => 'POGON 1'],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('location'));
        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_from'));
        $this->assertFalse($page->isTableColumnToggledHidden('name'));
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertTrue($page->isTableColumnToggledHidden('location'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_both_deadline_filters_show_the_deadline_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['isteklo', 'uskoro'] as $filter) {
            $page->tableFilters = [
                $filter => ['isActive' => true],
            ];

            $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('location'));
            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_from'));

            $page->tableFilters = [
                $filter => ['isActive' => false],
            ];

            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
        }

        $this->assertSame($original, $page->tableColumns);
    }

    public function test_combined_filters_show_both_columns_and_preserve_preferences(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'location' => ['value' => 'POGON 1'],
            'isteklo' => ['isActive' => true],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('location'));
        $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));

        $page->tableFilters = [
            'location' => ['value' => null],
            'isteklo' => ['isActive' => true],
        ];

        $this->assertTrue($page->isTableColumnToggledHidden('location'));
        $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));

        $page->tableFilters = null;

        $this->assertTrue($page->isTableColumnToggledHidden('location'));
        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
        $this->assertFalse($page->isTableColumnToggledHidden('name'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_record_status_and_filter_lock_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'trashed'],
            'zakljucaj_filtre' => ['isActive' => true],
            'location' => ['value' => ''],
            'isteklo' => ['isActive' => false],
            'uskoro' => ['isActive' => 'false'],
        ];

        $page->tableDeferredFilters = [
            'location' => ['value' => 'POGON 2'],
            'uskoro' => ['isActive' => true],
        ];

        $this->assertTrue($page->isTableColumnToggledHidden('location'));
        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_from'));
        $this->assertFalse($page->isTableColumnToggledHidden('name'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_existing_dashboard_overview_parameters_show_deadline_column(): void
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

                $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));
                $this->assertTrue($page->isTableColumnToggledHidden('location'));
            }

            request()->query->replace(['pregled' => 'all']);

            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertSame($original, $page->tableColumns);
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_permission_hidden_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'location' => ['value' => 'POGON 1'],
            'uskoro' => ['isActive' => true],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('name')->toggleable(),
            TextColumn::make('location')->toggleable()->hidden(),
            TextColumn::make('examination_valid_until')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('name', $visible);
        $this->assertContains('examination_valid_until', $visible);
        $this->assertNotContains('location', $visible);
    }
}
