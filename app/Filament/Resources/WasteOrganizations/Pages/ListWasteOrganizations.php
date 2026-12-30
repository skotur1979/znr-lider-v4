<?php

namespace App\Filament\Resources\WasteOrganizations\Pages;

use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\WasteOrganizations\WasteOrganizationResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Auth;

class ListWasteOrganizations extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = WasteOrganizationResource::class;

    /**
     * Aktivni filteri privremeno prikazuju status i datum deaktiviranja.
     * Korisnički odabir kolona ostaje nepromijenjen.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        if ($this->hasColumnVisibilityFilterValue('is_active')) {
            $columns[] = 'is_active';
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
                ->label('Nova organizacija')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        Auth::user() !== null
                        && ! Auth::user()->isSuperAdmin()
                ),
        ];
    }
}