<?php

namespace App\Filament\Resources\WorkLocations\Pages;

use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListWorkLocations extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        WorkLocationResource::class;

    /**
     * Privremeni prikaz vrste, statusa i relevantnih datuma.
     * Postojeći odabir kolona ostaje nepromijenjen.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        if ($this->hasColumnVisibilityFilterValue('type')) {
            $columns[] = 'type';
        }

        $status = data_get($this->getTableFilterState('status'), 'value');
        $archived = $this->hasColumnVisibilityToggleFilter('archived');

        if (filled($status) || $archived) {
            $columns[] = 'status';
        }

        if ($status === WorkLocation::STATUS_COMPLETED) {
            $columns[] = 'actual_end_date';
        }

        if ($this->hasColumnVisibilityToggleFilter('overdue')) {
            $columns[] = 'planned_end_date';
        }

        if ($archived) {
            $columns[] = 'archived_at';
        }

        return $columns;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova lokacija ili Gradilište'),
        ];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }
}
