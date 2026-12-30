<?php

namespace Tests\Feature;

use App\Filament\Resources\FirstAidKits\Pages\ListFirstAidKits;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class FirstAidKitsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListFirstAidKits
    {
        $page = new ListFirstAidKits();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'location',
            ],
            [
                'location',
                'inspected_at',
                'items_count',
                'items_summary',
            ]
        );

        return $page;
    }

    public function test_expired_items_filter_temporarily_shows_item_deadline_summary(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'expired_items' => ['value' => 'expired'],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('items_summary'));
        $this->assertTrue($page->isTableColumnToggledHidden('inspected_at'));
        $this->assertTrue($page->isTableColumnToggledHidden('items_count'));
        $this->assertFalse($page->isTableColumnToggledHidden('location'));
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertTrue($page->isTableColumnToggledHidden('items_summary'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_unknown_and_unapplied_filter_values_do_not_show_summary(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'expired_items' => ['value' => 'expired'],
        ];

        foreach ([null, '', 'all', 'unknown'] as $value) {
            $page->tableFilters = [
                'expired_items' => ['value' => $value],
            ];

            $this->assertTrue($page->isTableColumnToggledHidden('items_summary'));
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_existing_dashboard_overview_parameters_show_item_deadline_summary(): void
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

                $this->assertFalse($page->isTableColumnToggledHidden('items_summary'));
                $this->assertTrue($page->isTableColumnToggledHidden('inspected_at'));
                $this->assertTrue($page->isTableColumnToggledHidden('items_count'));
                $this->assertSame($original, $page->tableColumns);
            }

            request()->query->replace(['pregled' => 'all']);

            $this->assertTrue($page->isTableColumnToggledHidden('items_summary'));
            $this->assertSame($original, $page->tableColumns);
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_user_selected_summary_remains_visible_after_filter_is_removed(): void
    {
        $page = $this->page();
        $page->tableColumns[3]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'expired_items' => ['value' => 'expired'],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('items_summary'));

        $page->tableFilters = null;

        $this->assertFalse($page->isTableColumnToggledHidden('items_summary'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_permission_hidden_view_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'expired_items' => ['value' => 'expired'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('location')->toggleable(),
            ViewColumn::make('items_summary')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('location', $visible);
        $this->assertNotContains('items_summary', $visible);
    }
}
