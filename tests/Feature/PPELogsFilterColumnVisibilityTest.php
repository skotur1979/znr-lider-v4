<?php

namespace Tests\Feature;

use App\Filament\Resources\PPELogs\Pages\ListPPELogs;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class PPELogsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListPPELogs
    {
        $page = new ListPPELogs();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'user_last_name',
            ],
            [
                'user_last_name',
                'user_oib',
                'nazivi',
                'izdano',
                'istek',
            ]
        );

        return $page;
    }

    public function test_both_deadline_filters_show_item_names_and_deadlines(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['isteklo', 'istek'] as $filter) {
            $page->tableFilters = [
                'pregled' => ['value' => $filter],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertFalse($page->isTableColumnToggledHidden('nazivi'));
            $this->assertFalse($page->isTableColumnToggledHidden('istek'));
            $this->assertTrue($page->isTableColumnToggledHidden('izdano'));
            $this->assertTrue($page->isTableColumnToggledHidden('user_oib'));
            $this->assertFalse($page->isTableColumnToggledHidden('user_last_name'));
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertTrue($page->isTableColumnToggledHidden('nazivi'));
            $this->assertTrue($page->isTableColumnToggledHidden('istek'));
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_all_deactivated_and_unapplied_filter_do_not_show_deadline_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'pregled' => ['value' => 'istek'],
        ];

        foreach ([null, '', 'svi', 'deaktivirani', 'unknown'] as $filter) {
            $page->tableFilters = [
                'pregled' => ['value' => $filter],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertTrue($page->isTableColumnToggledHidden('nazivi'));
            $this->assertTrue($page->isTableColumnToggledHidden('istek'));
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_dashboard_mapped_filter_state_controls_visibility(): void
    {
        $page = $this->page();
        $query = request()->query->all();

        try {
            // Vrijednosti koje postojeći mount() postavlja iz URL-a.
            foreach (['isteklo' => 'isteklo', 'uskoro' => 'istek'] as $overview => $filter) {
                request()->query->replace(['pregled' => $overview]);

                $page->tableFilters = [
                    'pregled' => ['value' => $filter],
                ];

                $this->assertFalse($page->isTableColumnToggledHidden('nazivi'));
                $this->assertFalse($page->isTableColumnToggledHidden('istek'));

                // Primijenjeni filter ima prednost nad starim dashboard URL-om.
                $page->tableFilters = [
                    'pregled' => ['value' => 'svi'],
                ];

                $this->assertTrue($page->isTableColumnToggledHidden('nazivi'));
                $this->assertTrue($page->isTableColumnToggledHidden('istek'));
            }
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_user_selected_item_name_remains_visible_after_filter_is_removed(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'pregled' => ['value' => 'istek'],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('nazivi'));
        $this->assertFalse($page->isTableColumnToggledHidden('istek'));

        $page->tableFilters = null;

        $this->assertFalse($page->isTableColumnToggledHidden('nazivi'));
        $this->assertTrue($page->isTableColumnToggledHidden('istek'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_permission_hidden_view_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'pregled' => ['value' => 'isteklo'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('user_last_name')->toggleable(),
            ViewColumn::make('nazivi')->toggleable()->hidden(),
            ViewColumn::make('istek')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('user_last_name', $visible);
        $this->assertContains('istek', $visible);
        $this->assertNotContains('nazivi', $visible);
    }
}
