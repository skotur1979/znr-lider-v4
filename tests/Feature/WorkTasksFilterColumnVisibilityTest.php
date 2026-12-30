<?php

namespace Tests\Feature;

use App\Filament\Resources\WorkTasks\Pages\ListWorkTasks;
use App\Models\User;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WorkTasksFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWorkTasks
    {
        $page = new ListWorkTasks();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'title',
            ],
            [
                'title',
                'description',
                'due_date',
                'is_done',
                'is_shared_with_organization',
                'completed_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWorkTasks $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_mount_sets_dashboard_status_before_table_is_initialized(): void
    {
        $user = (new User())->forceFill([
            'id' => 1,
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $this->actingAs($user);

        $originalQuery = request()->query->all();

        try {
            foreach ([null, 'open', 'closed', 'invalid'] as $status) {
                request()->query->replace(
                    $status === null ? [] : ['status' => $status]
                );

                $page = $this->page();
                $originalColumns = $page->tableColumns;
                $page->tableFilters = [
                    'status' => ['value' => 'closed'],
                    'zakljucaj_filtre' => ['isActive' => true],
                ];

                $table = new \ReflectionProperty($page, 'table');
                $this->assertFalse($table->isInitialized($page));

                $page->mount();

                $expected = in_array($status, ['open', 'closed'], true)
                    ? $status
                    : null;

                $this->assertSame(
                    $expected,
                    data_get($page->tableFilters, 'status.value')
                );
                $this->assertSame(
                    ['isActive' => true],
                    $page->tableFilters['zakljucaj_filtre']
                );
                $this->assertSame($originalColumns, $page->tableColumns);

                $this->assertVisibleColumns($page, match ($expected) {
                    'open' => ['title', 'is_done'],
                    'closed' => ['title', 'is_done', 'completed_at'],
                    default => ['title'],
                });
            }
        } finally {
            request()->query->replace($originalQuery);
        }
    }

    public function test_open_filter_shows_only_done_column_temporarily(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'open'],
        ];

        $this->assertVisibleColumns($page, ['title', 'is_done']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['title']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_closed_filter_shows_done_and_completion_columns_temporarily(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'closed'],
        ];

        $this->assertVisibleColumns($page, ['title', 'is_done', 'completed_at']);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['title']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_switching_status_and_filter_lock_preserves_original_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[3]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'closed'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['title', 'is_done', 'completed_at']);

        $page->tableFilters['status']['value'] = 'open';

        $this->assertVisibleColumns($page, ['title', 'is_done']);

        unset($page->tableFilters['status']);

        $this->assertVisibleColumns($page, ['title', 'is_done']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_unapplied_and_invalid_status_do_not_show_unrelated_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'status' => ['value' => 'closed'],
        ];

        foreach ([null, '', 'all', 'unknown'] as $value) {
            $page->tableFilters = [
                'status' => ['value' => $value],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertVisibleColumns($page, ['title']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_user_selected_completion_column_stays_visible_after_filter_removal(): void
    {
        $page = $this->page();
        $page->tableColumns[5]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'closed'],
        ];

        $this->assertVisibleColumns($page, ['title', 'is_done', 'completed_at']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['title', 'completed_at']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'status' => ['value' => 'closed'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('title')->toggleable(),
            IconColumn::make('is_done')->boolean()->toggleable(),
            TextColumn::make('completed_at')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('title', $visible);
        $this->assertContains('is_done', $visible);
        $this->assertNotContains('completed_at', $visible);
    }
}
