<?php

namespace App\Filament\Resources\WasteTrackingForms\Pages;

use App\Exports\WasteTrackingFormsExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\WasteTrackingForms\WasteTrackingFormResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Maatwebsite\Excel\Facades\Excel;

class ListWasteTrackingForms extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        WasteTrackingFormResource::class;

    /**
     * Primijenjeni filteri privremeno prikazuju odgovarajuće kolone.
     * Godina se odnosi na povezani ONTO obrazac, ne na datum primopredaje.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        $status = data_get($this->getTableFilterState('status'), 'value');

        if (filled($status)) {
            $columns[] = 'status';
        }

        if ($status === 'locked') {
            $columns[] = 'locked_at';
        }

        $ontoSelected = $this->hasColumnVisibilityFilterValue('onto_record_id');

        if ($ontoSelected) {
            $columns[] = 'onto_record_id';
            $columns[] = 'ontoRecord.organizationLocation.name';
            $columns[] = 'ontoRecord.wasteType.waste_code';
            $columns[] = 'ontoRecord.wasteType.name';
        }

        if ($ontoSelected || filled(data_get($this->getTableFilterState('year'), 'year'))) {
            $columns[] = 'ontoRecord.year';
        }

        if (in_array(
            data_get($this->getTableFilterState('record_status'), 'value'),
            ['trashed', 'all'],
            true
        )) {
            $columns[] = 'deleted_at';
        }

        return $columns;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi prateći list')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        WasteTrackingFormResource::canCreate()
                )
                ->before(
                    WasteTrackingFormResource::beforeModulePermission(
                        'create'
                    )
                ),

            Action::make('exportExcel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->action(function () {
                    if (
                        ! WasteTrackingFormResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    $ids = $this
                        ->getFilteredSortedTableQuery()
                        ->pluck('waste_tracking_forms.id')
                        ->toArray();

                    return Excel::download(
                        new WasteTrackingFormsExport($ids),
                        'prateci-listovi-'
                            . now()->format('Y-m-d')
                            . '.xlsx'
                    );
                }),
        ];
    }
}