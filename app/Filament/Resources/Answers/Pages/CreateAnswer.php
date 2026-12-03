<?php

namespace App\Filament\Resources\Answers\Pages;

use App\Filament\Resources\Answers\AnswerResource;
use App\Filament\Resources\Questions\QuestionResource;
use App\Models\Question;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateAnswer extends CreateRecord
{
    protected static string $resource = AnswerResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        /*
        * 1. PROVJERA OVLASTI
        *
        * Superadmin:
        * može dodavati odgovore globalnim pitanjima.
        *
        * Glavni korisnik:
        * može dodavati odgovore pitanjima
        * vlastite organizacije.
        *
        * Podkorisnik:
        * može dodavati odgovore samo ako
        * ima dodijeljenu ovlast answers:create.
        *
        * Potreban je i pregled pitanja i testova.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && AnswerResource::canCreate()
            && $user->hasModulePermission(
                'answers',
                'create'
            )
            && $user->hasModulePermission(
                'questions',
                'view'
            )
            && $user->hasModulePermission(
                'tests',
                'view'
            ),
            403
        );

        /*
        * 2. DOHVAT PITANJA
        *
        * Koristimo postojeći organizacijski
        * scope iz QuestionResource.
        *
        * Time sprječavamo:
        * - dodavanje odgovora tuđem pitanju
        * - dodavanje u globalni original
        *   od strane organizacijskog korisnika
        * - manipulaciju question_id vrijednošću
        *   kroz Livewire zahtjev.
        */
        $question = QuestionResource::getManageableQuery()
            ->whereKey($data['question_id'] ?? null)
            ->firstOrFail();

        $question->loadMissing('test');

        /*
        * 3. PROVJERA TESTA
        *
        * Pitanje mora pripadati testu kojim
        * korisnik smije upravljati.
        *
        * Ne dopuštamo dodavanje odgovora
        * u arhivirani test.
        */
        abort_unless(
            $question->test !== null
            && QuestionResource::canManageQuestion(
                $question
            )
            && ! $question->test->is_archived,
            403
        );

        /*
        * 4. SERVERSKO POSTAVLJANJE VEZA
        *
        * question_id i user_id određuju se
        * na temelju provjerenog pitanja.
        *
        * Ne prihvaćamo manipulirane vrijednosti
        * vlasništva iz obrasca.
        */
        $data['question_id'] = $question->getKey();

        $data['user_id'] = $question->test->user_id;

        /*
        * Novi odgovor nema izvorni globalni
        * odgovor jer nije nastao kopiranjem.
        */
        $data['source_answer_id'] = null;

        /*
        * Novi odgovor je zadano aktivan.
        *
        * Ako korisnik u obrascu izričito
        * isključi odgovor, poštujemo to.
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