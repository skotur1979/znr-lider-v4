<?php

namespace App\Filament\Resources\Answers\Pages;

use App\Filament\Resources\Answers\AnswerResource;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAnswers extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource = AnswerResource::class;

    /**
     * Odabrani test privremeno prikazuje naziv testa u tablici.
     */
    protected function getFilterRequiredColumns(): array
    {
        return $this->hasColumnVisibilityFilterValue('test_id')
            ? ['question.test.naziv']
            : [];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'screen-2xl';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Novi odgovor')
            ->icon('heroicon-o-plus'),
        ];
    }
}