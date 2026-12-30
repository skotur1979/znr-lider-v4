<?php

namespace App\Filament\Resources\OntoRecords\Pages;

use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\OntoRecords\OntoRecordResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListOntoRecords extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = OntoRecordResource::class;

    /**
     * Prikaz kolona koje objašnjavaju trenutno primijenjene ONTO filtre.
     * Postavke korisnika i postojeći upiti ostaju nepromijenjeni.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        foreach ([
            'waste_organization_id' => ['organization.company_name'],
            'waste_organization_location_id' => ['organizationLocation.name'],
            'waste_type_id' => ['wasteType.waste_code', 'wasteType.name'],
        ] as $filter => $relatedColumns) {
            if ($this->hasColumnVisibilityFilterValue($filter)) {
                $columns = array_merge($columns, $relatedColumns);
            }
        }

        if (filled(data_get($this->getTableFilterState('year'), 'year'))) {
            $columns[] = 'year';
        }

        $closed = data_get($this->getTableFilterState('is_closed'), 'value');

        if (filled($closed)) {
            $columns[] = 'is_closed';

            if ((bool) (int) $closed) {
                $columns[] = 'closing_date';
            }
        }

        // TrashedFilter prikazuje deaktivirane zapise ili sve zapise
        // ako je odabrana vrijednost 0 odnosno 1.
        if ($this->hasColumnVisibilityFilterValue('trashed')) {
            $columns[] = 'deleted_at';
        }

        return $columns;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi ONTO obrazac')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        OntoRecordResource::canCreate()
                ),
        ];
    }
}