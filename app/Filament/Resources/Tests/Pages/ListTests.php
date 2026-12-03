<?php

namespace App\Filament\Resources\Tests\Pages;

use App\Filament\Resources\Tests\TestResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListTests extends ListRecords
{
    protected static string $resource = TestResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi test')
                ->icon('heroicon-o-plus')

                /*
                * Superadmin:
                * može stvarati globalne testove.
                *
                * Glavni korisnik:
                * može stvarati organizacijske testove.
                *
                * Podkorisnik:
                * nema gumb Novi test.
                *
                * Poslužiteljska zaštita postoji
                * i u CreateTest.php.
                */
                ->visible(
                    fn (): bool =>
                        TestResource::canCreate()
                ),
        ];
    }
}