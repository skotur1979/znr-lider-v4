<?php

namespace App\Filament\Resources\Tests\Pages;

use App\Filament\Resources\Tests\TestResource;
use Filament\Resources\Pages\EditRecord;

class EditTest extends EditRecord
{
    protected static string $resource = TestResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /*
        * Serverska provjera uređivanja.
        *
        * TestResource::canEdit() provjerava:
        * - pravo uređivanja
        * - organizacijsko vlasništvo
        * - globalni / organizacijski status
        *
        * Globalni original može mijenjati
        * samo superadmin.
        *
        * Organizacijski test mogu mijenjati
        * glavni korisnik i podkorisnik
        * s dodijeljenom ovlasti update.
        */
        abort_unless(
            $this->record !== null
            && TestResource::canEdit(
                $this->record
            ),
            403
        );

        /*
        * Ownership testa ne smije se
        * mijenjati kroz obrazac.
        */
        $data['user_id'] =
            $this->record->user_id;

        /*
        * Veza s globalnim originalom
        * također se ne smije mijenjati.
        *
        * Ako je test organizacijska kopija,
        * source_test_id uvijek ostaje isti.
        *
        * Ako je izvorni test, vrijednost
        * ostaje NULL.
        */
        $data['source_test_id'] =
            $this->record->source_test_id;

        /*
        * Arhiviranje se obavlja isključivo
        * kroz posebne akcije u TestResource.
        *
        * Običan Edit obrazac ne smije
        * mijenjati status arhiviranja.
        */
        $data['is_archived'] =
            (bool) $this->record->is_archived;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->previousUrl
            ?? static::getResource()::getUrl('index');
    }
}