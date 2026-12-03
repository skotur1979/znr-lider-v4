<?php

namespace App\Filament\Resources\Tests\Pages;

use App\Filament\Resources\Tests\TestResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateTest extends CreateRecord
{
    protected static string $resource = TestResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        /*
        * Pristup aplikaciji i stvaranje testova
        * moraju biti dopušteni.
        *
        * Superadmin:
        * - može stvarati globalne testove.
        *
        * Glavni korisnik:
        * - može stvarati testove svoje organizacije.
        *
        * Podkorisnik:
        * - ne može samostalno stvarati testove.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && TestResource::canCreate(),
            403
        );

        /*
        * Ownership i status novog testa
        * određuju se isključivo na serveru.
        *
        * Ne prihvaćamo moguće manipulirane
        * vrijednosti iz obrasca.
        */
        $data['source_test_id'] = null;

        $data['is_archived'] = false;

        /*
        * Superadmin stvara globalni original.
        */
        if ($user->isSuperAdmin()) {
            $data['user_id'] = null;

            return $data;
        }

        /*
        * Novi organizacijski test može
        * stvarati samo glavni korisnik.
        */
        abort_unless(
            $user->isOrgAdmin()
            && $user->hasModulePermission(
                'tests',
                'create'
            ),
            403
        );

        /*
        * Organizacijski test uvijek pripada
        * glavnom korisniku organizacije.
        */
        $data['user_id'] = (int) $user->ownerId();

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}