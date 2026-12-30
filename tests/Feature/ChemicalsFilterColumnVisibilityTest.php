<?php

namespace Tests\Feature;

use App\Filament\Resources\Chemicals\Pages\ListChemicals;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class ChemicalsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListChemicals
    {
        $page = new ListChemicals();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'product_name',
            ],
            [
                'product_name',
                'usage_location',
                'hazard_pictograms',
                'h_statements',
                'p_statements',
                'stl_hzjz',
                'voc',
            ]
        );

        return $page;
    }

    public function test_usage_location_filter_temporarily_shows_matching_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'usage_location' => ['value' => 'POGON 1'],
            'status' => ['value' => 'active'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('usage_location'));
        $this->assertFalse($page->isTableColumnToggledHidden('product_name'));

        foreach ([
            'hazard_pictograms',
            'h_statements',
            'p_statements',
            'stl_hzjz',
            'voc',
        ] as $otherColumn) {
            $this->assertTrue($page->isTableColumnToggledHidden($otherColumn));
        }

        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertTrue($page->isTableColumnToggledHidden('usage_location'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_record_status_lock_and_unapplied_filter_do_not_show_location(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'usage_location' => ['value' => ''],
            'status' => ['value' => 'trashed'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $page->tableDeferredFilters = [
            'usage_location' => ['value' => 'POGON 2'],
        ];

        $this->assertTrue($page->isTableColumnToggledHidden('usage_location'));
        $this->assertFalse($page->isTableColumnToggledHidden('product_name'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_user_selected_location_remains_visible_after_filter_is_removed(): void
    {
        $page = $this->page();
        $page->tableColumns[1]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'usage_location' => ['value' => 'POGON 1'],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('usage_location'));

        $page->tableFilters = null;

        $this->assertFalse($page->isTableColumnToggledHidden('usage_location'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_permission_hidden_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'usage_location' => ['value' => 'POGON 1'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('product_name')->toggleable(),
            TextColumn::make('usage_location')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('product_name', $visible);
        $this->assertNotContains('usage_location', $visible);
    }
}
