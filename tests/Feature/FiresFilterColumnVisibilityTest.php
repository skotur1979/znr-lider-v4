<?php

namespace Tests\Feature;

use App\Filament\Resources\Fires\Pages\ListFires;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class FiresFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListFires
    {
        $page = new ListFires();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'place',
            ],
            [
                'place',
                'type',
                'examination_valid_from',
                'examination_valid_until',
                'regular_examination_valid_from',
                'regular_examination_valid_until',
            ]
        );

        return $page;
    }

    public function test_periodic_examination_filters_show_only_periodic_deadline(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            'examination_validity_expired',
            'examination_validity_expiring',
        ] as $filter) {
            $page->tableFilters = [
                $filter => ['isActive' => true],
            ];

            $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_from'));
            $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_from'));
            $this->assertFalse($page->isTableColumnToggledHidden('place'));
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_record_status_lock_and_unapplied_filters_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'trashed'],
            'zakljucaj_filtre' => ['isActive' => true],
            'examination_validity_expired' => ['isActive' => false],
            'examination_validity_expiring' => ['isActive' => 'false'],
        ];

        $page->tableDeferredFilters = [
            'examination_validity_expiring' => ['isActive' => true],
        ];

        $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
        $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_until'));
        $this->assertTrue($page->isTableColumnToggledHidden('type'));
        $this->assertFalse($page->isTableColumnToggledHidden('place'));
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_dashboard_overview_shows_both_deadline_columns(): void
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
                $this->assertFalse($page->isTableColumnToggledHidden('regular_examination_valid_until'));
                $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_from'));
                $this->assertSame($original, $page->tableColumns);
            }

            request()->query->replace(['pregled' => 'all']);

            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_until'));
            $this->assertSame($original, $page->tableColumns);
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_combined_dashboard_and_table_filter_preserve_user_preferences(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;
        $query = request()->query->all();

        try {
            request()->query->replace(['pregled' => 'isteklo']);

            $page->tableFilters = [
                'examination_validity_expired' => ['isActive' => true],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertFalse($page->isTableColumnToggledHidden('regular_examination_valid_until'));

            request()->query->replace([]);

            $this->assertFalse($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_until'));

            $page->tableFilters = null;

            $this->assertTrue($page->isTableColumnToggledHidden('examination_valid_until'));
            $this->assertTrue($page->isTableColumnToggledHidden('regular_examination_valid_until'));
            $this->assertFalse($page->isTableColumnToggledHidden('place'));
            $this->assertSame($original, $page->tableColumns);
        } finally {
            request()->query->replace($query);
        }
    }

    public function test_permission_hidden_column_stays_hidden_even_with_active_overview(): void
    {
        $page = $this->page();
        $query = request()->query->all();

        try {
            request()->query->replace(['pregled' => 'uskoro']);

            $table = Table::make($page)->columns([
                TextColumn::make('place')->toggleable(),
                TextColumn::make('examination_valid_until')->toggleable(),
                TextColumn::make('regular_examination_valid_until')->toggleable()->hidden(),
            ]);

            $visible = array_map(
                fn ($column): string => $column->getName(),
                $table->getVisibleColumns()
            );

            $this->assertContains('place', $visible);
            $this->assertContains('examination_valid_until', $visible);
            $this->assertNotContains('regular_examination_valid_until', $visible);
        } finally {
            request()->query->replace($query);
        }
    }
}
