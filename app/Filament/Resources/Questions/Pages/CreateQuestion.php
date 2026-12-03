<?php

namespace App\Filament\Resources\Questions\Pages;

use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Tests\TestResource;
use App\Models\Test;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateQuestion extends CreateRecord
{
    protected static string $resource = QuestionResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        /*
        * Provjera prava stvaranja pitanja.
        *
        * Superadmin:
        * može dodavati pitanja globalnim testovima.
        *
        * Glavni korisnik:
        * može dodavati pitanja organizacijskim testovima.
        *
        * Podkorisnik:
        * može dodavati pitanja samo ako ima
        * dodijeljenu ovlast questions:create.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && QuestionResource::canCreate()
            && $user->hasModulePermission(
                'questions',
                'create'
            ),
            403
        );

        /*
        * Test mora biti unutar dopuštenog
        * administracijskog upita.
        *
        * Time sprječavamo:
        * - odabir tuđeg organizacijskog testa
        * - izravno dodavanje u globalni original
        *   od strane organizacijskog korisnika
        * - manipulaciju test_id vrijednošću
        *   kroz Livewire zahtjev.
        */
        $test = TestResource::getManageableQuery()
            ->whereKey($data['test_id'] ?? null)
            ->firstOrFail();

        /*
        * Dodatna provjera vlasništva.
        *
        * Ne dopuštamo dodavanje pitanja
        * u arhivirani test.
        */
        abort_unless(
            TestResource::canManageTest($test)
            && ! $test->is_archived,
            403
        );

        /*
        * Pripadnost testu i organizaciji
        * određuje se isključivo na serveru.
        */
        $data['test_id'] = $test->getKey();

        $data['user_id'] = $test->user_id;

        /*
        * Novo pitanje nije organizacijska
        * kopija nekog drugog pitanja.
        */
        $data['source_question_id'] = null;

        /*
        * Novo pitanje je zadano aktivno.
        */
        $data['is_active'] =
            (bool) ($data['is_active'] ?? true);

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}