<?php

namespace Tests\Feature;

use App\Filament\Resources\Answers\Pages\ListAnswers;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class AnswersFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListAnswers
    {
        $page = new ListAnswers();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'tekst',
            ],
            [
                'tekst',
                'question.test.naziv',
                'question_number',
                'question.tekst',
                'is_active',
                'is_correct',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListAnswers $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_applied_test_filter_temporarily_shows_only_test_name_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['12', 34] as $testId) {
            $page->tableFilters = [
                'test_id' => ['value' => $testId],
            ];

            $this->assertVisibleColumns($page, ['tekst', 'question.test.naziv']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['tekst']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_blank_and_unapplied_filter_do_not_show_test_name_column(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'test_id' => ['value' => '12'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'test_id' => ['value' => $value],
            ];

            $this->assertVisibleColumns($page, ['tekst']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_user_selected_test_column_remains_visible_after_filter_removal(): void
    {
        $page = $this->page();
        $page->tableColumns[1]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'test_id' => ['value' => '12'],
        ];

        $this->assertVisibleColumns($page, ['tekst', 'question.test.naziv']);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['tekst', 'question.test.naziv']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'test_id' => ['value' => '12'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('tekst')->toggleable(),
            TextColumn::make('question.test.naziv')->toggleable()->hidden(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('tekst', $visible);
        $this->assertNotContains('question.test.naziv', $visible);
    }
}
