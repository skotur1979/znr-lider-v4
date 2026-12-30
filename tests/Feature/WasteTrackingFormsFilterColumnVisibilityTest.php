<?php

namespace Tests\Feature;

use App\Filament\Resources\WasteTrackingForms\Pages\ListWasteTrackingForms;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Tests\TestCase;

class WasteTrackingFormsFilterColumnVisibilityTest extends TestCase
{
    private function page(): ListWasteTrackingForms
    {
        $page = new ListWasteTrackingForms();

        $page->tableColumns = array_map(
            fn (string $name): array => [
                'type' => 'column',
                'name' => $name,
                'isToggled' => $name === 'document_number',
            ],
            [
                'document_number',
                'form_version_label',
                'handover_date',
                'ontoRecord.organizationLocation.name',
                'onto_record_id',
                'ontoRecord.year',
                'ontoRecord.wasteType.waste_code',
                'ontoRecord.wasteType.name',
                'quantity_kg',
                'status',
                'locked_at',
                'deleted_at',
            ]
        );

        return $page;
    }

    private function assertVisibleColumns(ListWasteTrackingForms $page, array $expected): void
    {
        foreach ($page->tableColumns as $column) {
            $this->assertSame(
                ! in_array($column['name'], $expected, true),
                $page->isTableColumnToggledHidden($column['name']),
                $column['name']
            );
        }
    }

    public function test_document_status_shows_locking_date_only_for_locked_documents(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach ([
            'draft' => ['document_number', 'status'],
            'locked' => ['document_number', 'status', 'locked_at'],
        ] as $status => $expected) {
            $page->tableFilters = [
                'status' => ['value' => $status],
            ];

            $this->assertVisibleColumns($page, $expected);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['document_number']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_onto_filter_temporarily_shows_exact_reference_and_related_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableFilters = [
            'onto_record_id' => ['value' => '12'],
        ];

        $this->assertVisibleColumns($page, [
            'document_number',
            'onto_record_id',
            'ontoRecord.organizationLocation.name',
            'ontoRecord.wasteType.waste_code',
            'ontoRecord.wasteType.name',
            'ontoRecord.year',
        ]);
        $this->assertSame($original, $page->tableColumns);

        $page->tableFilters = null;

        $this->assertVisibleColumns($page, ['document_number']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_year_filter_shows_onto_year_not_handover_date(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['2026', 2027] as $year) {
            $page->tableFilters = [
                'year' => ['year' => $year],
            ];

            $this->assertVisibleColumns($page, ['document_number', 'ontoRecord.year']);
            $this->assertSame($original, $page->tableColumns);

            $page->tableFilters = null;

            $this->assertVisibleColumns($page, ['document_number']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_record_status_shows_deactivation_date_for_trashed_and_all_records(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        foreach (['active', 'trashed', 'all', null] as $status) {
            $page->tableFilters = [
                'record_status' => ['value' => $status],
            ];

            $expected = ['document_number'];

            if (in_array($status, ['trashed', 'all'], true)) {
                $expected[] = 'deleted_at';
            }

            $this->assertVisibleColumns($page, $expected);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_combined_filters_show_required_columns_and_preserve_user_selection(): void
    {
        $page = $this->page();
        $page->tableColumns[6]['isToggled'] = true;
        $original = $page->tableColumns;

        $page->tableFilters = [
            'status' => ['value' => 'locked'],
            'onto_record_id' => ['value' => '12'],
            'year' => ['year' => '2026'],
            'record_status' => ['value' => 'all'],
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, [
            'document_number',
            'onto_record_id',
            'ontoRecord.organizationLocation.name',
            'ontoRecord.wasteType.waste_code',
            'ontoRecord.wasteType.name',
            'ontoRecord.year',
            'status',
            'locked_at',
            'deleted_at',
        ]);
        $this->assertSame($original, $page->tableColumns);

        unset($page->tableFilters['onto_record_id'], $page->tableFilters['record_status']);
        $page->tableFilters['status']['value'] = 'draft';

        $this->assertVisibleColumns($page, [
            'document_number',
            'ontoRecord.wasteType.waste_code',
            'ontoRecord.year',
            'status',
        ]);

        $page->tableFilters = [
            'zakljucaj_filtre' => ['isActive' => true],
        ];

        $this->assertVisibleColumns($page, ['document_number', 'ontoRecord.wasteType.waste_code']);
        $this->assertSame($original, $page->tableColumns);
    }

    public function test_blank_unapplied_and_lock_filters_do_not_show_extra_columns(): void
    {
        $page = $this->page();
        $original = $page->tableColumns;

        $page->tableDeferredFilters = [
            'status' => ['value' => 'locked'],
            'onto_record_id' => ['value' => '12'],
            'year' => ['year' => '2026'],
            'record_status' => ['value' => 'trashed'],
        ];

        foreach ([null, ''] as $value) {
            $page->tableFilters = [
                'status' => ['value' => $value],
                'onto_record_id' => ['value' => $value],
                'year' => ['year' => $value],
                'record_status' => ['value' => $value],
                'zakljucaj_filtre' => ['isActive' => true],
            ];

            $this->assertVisibleColumns($page, ['document_number']);
            $this->assertSame($original, $page->tableColumns);
        }
    }

    public function test_hidden_column_rule_remains_effective_with_active_filter(): void
    {
        $page = $this->page();

        $page->tableFilters = [
            'onto_record_id' => ['value' => '12'],
        ];

        $table = Table::make($page)->columns([
            TextColumn::make('document_number')->toggleable(),
            TextColumn::make('onto_record_id')->toggleable()->hidden(),
            TextColumn::make('ontoRecord.year')->toggleable(),
            TextColumn::make('ontoRecord.wasteType.waste_code')->toggleable(),
        ]);

        $visible = array_map(
            fn ($column): string => $column->getName(),
            $table->getVisibleColumns()
        );

        $this->assertContains('document_number', $visible);
        $this->assertContains('ontoRecord.year', $visible);
        $this->assertContains('ontoRecord.wasteType.waste_code', $visible);
        $this->assertNotContains('onto_record_id', $visible);
    }
}
