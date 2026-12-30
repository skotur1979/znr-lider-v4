<?php

namespace Tests\Feature;

use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class ActivityLogsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListActivityLogs
    {
        $page = new ListActivityLogs();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'title',
            ],
            [
                'created_at',
                'user.name',
                'module',
                'action',
                'title',
                'description',
                'ip_address',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListActivityLogs $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_module_filter_temporarily_shows_module_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['Zaposlenici', 'Radna oprema'] as $module) {
            $page->tableFilters = [
                'module' => ['value' => $module],
            ];

            $this->assertVisibleColumns($page, ['title', 'module']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['title']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_all_action_filter_options_temporarily_show_action_column_only(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            'created', 'updated', 'deleted', 'import', 'export',
            'status', 'sent', 'login', 'logout', 'failed_login',
        ] as $action) {
            $page->tableFilters = [
                'action' => ['value' => $action],
            ];

            $this->assertVisibleColumns($page, ['title', 'action']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['title']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[2]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'module' => ['value' => 'Zaposlenici'],
            'action' => ['value' => 'updated'],
        ];

        $this->assertVisibleColumns($page, ['title', 'module', 'action']);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['module']);

        $this->assertVisibleColumns($page, ['title', 'module', 'action']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['title', 'module']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_empty_and_unapplied_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'module' => ['value' => 'Zaposlenici'],
            'action' => ['value' => 'login'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'module' => ['value' => $value],
                'action' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['title']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'module' => ['value' => 'Zaposlenici'],
            'action' => ['value' => 'login'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('title')->toggleable(),
            TextColumn::make('module')->toggleable()->hidden(),
            TextColumn::make('action')->toggleable(),
            TextColumn::make('ip_address')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('title', $visible);
        $this->assertContains('action', $visible);
        $this->assertNotContains('module', $visible);
        $this->assertNotContains('ip_address', $visible);
    }
}
