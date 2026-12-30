<?php

namespace App\Filament\Resources\Questions\Pages;

use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListQuestions extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = QuestionResource::class;

    /**
     * Odabrani test privremeno prikazuje naziv testa u tablici.
     */
    protected function getFilterRequiredColumns(): array
    {
        return $this->hasColumnVisibilityFilterValue('test_id')
            ? ['test.naziv']
            : [];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'screen-2xl';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Novo pitanje')
            ->icon('heroicon-o-plus'),
        ];
    }
}