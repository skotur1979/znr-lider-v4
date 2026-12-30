<?php

namespace Tests\Feature;

use App\Filament\Resources\Inspections\Pages\ListInspections;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class InspectionsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListInspections
    {
        $page = new ListInspections();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'title',
            ],
            [
                'title',
                'location',
                'workLocation.name',
                'inspection_type',
                'five_s_score',
                'findings_count',
            ]
        );

        return $page;
    }

    public function test_work_location_filter_temporarily_shows_linked_location_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('workLocation.name'));
        $this->assertFalse($page->isTableColumnToggledHidden('title'));

        foreach ([
            'location',
            'inspection_type',
            'five_s_score',
            'findings_count',
        ] as $otherColumn) {
            $this->assertTrue($page->isTableColumnToggledHidden($otherColumn));
        }

        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertTrue($page->isTableColumnToggledHidden('workLocation.name'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_and_unapplied_filter_do_not_show_linked_location_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'work_location_id' => ['value' => 8],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'work_location_id' => ['value' => $value],
            ];

            $this->assertTrue($page->isTableColumnToggledHidden('workLocation.name'));
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_user_selected_linked_location_remains_visible_after_filter_is_removed(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $this->assertFalse($page->isTableColumnToggledHidden('workLocation.name'));

        $page->tableFilters = null;

        $this->assertFalse($page->isTableColumnToggledHidden('workLocation.name'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_permission_hidden_column_stays_hidden_even_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'work_location_id' => ['value' => 7],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('title')->toggleable(),
            TextColumn::make('workLocation.name')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('title', $visible);
        $this->assertNotContains('workLocation.name', $visible);
    }
}
