<?php

namespace App\Filament\Resources\Answers\Pages;

use App\Filament\Resources\Answers\AnswerResource;
use App\Filament\Resources\Questions\QuestionResource;
use App\Models\Question;
use App\Models\Answer;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditAnswer extends EditRecord
{
    protected static string $resource = AnswerResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = Auth::user();

        $answer = $this->record;

        /*
        * 1. SERVERSKA PROVJERA UREĐIVANJA
        *
        * Nije dovoljno da korisnik uspije
        * otvoriti obrazac.
        *
        * Ponovno provjeravamo:
        * - autentifikaciju
        * - pristup aplikaciji
        * - pravo answers:update
        * - pregled pitanja i testova
        * - pravo uređivanja konkretnog odgovora.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && $answer instanceof Answer
            && $user->hasModulePermission(
                'answers',
                'update'
            )
            && $user->hasModulePermission(
                'questions',
                'view'
            )
            && $user->hasModulePermission(
                'tests',
                'view'
            )
            && AnswerResource::canEdit($answer),
            403
        );

        /*
        * 2. UČITAVANJE POSTOJEĆEG PITANJA
        *
        * Ne koristimo question_id poslan
        * kroz obrazac.
        *
        * Koristimo pitanje kojem odgovor
        * stvarno pripada u bazi.
        */
        $answer->loadMissing('question.test');

        $question = $answer->question;

        $test = $question?->test;

        /*
        * 3. PROVJERA ORGANIZACIJE
        *
        * Odgovor mora pripadati dopuštenom
        * testu i pitanju.
        *
        * Globalni original organizacijski
        * korisnik ne smije izravno uređivati.
        *
        * Arhivirani test potrebno je najprije
        * ponovno aktivirati.
        */
        abort_unless(
            $question !== null
            && $test !== null
            && QuestionResource::canManageQuestion(
                $question
            )
            && ! $test->is_archived,
            403
        );

        /*
        * 4. ZABRANA PREMJEŠTANJA ODGOVORA
        *
        * question_id uvijek ostaje izvorni.
        *
        * Tako čuvamo:
        * - pripadnost pitanju
        * - organizacijsku izolaciju
        * - organizacijske kopije
        * - povijesne rezultate.
        */
        $data['question_id'] = $answer->question_id;

        /*
        * 5. VLASNIŠTVO ODGOVORA
        *
        * Ownership uvijek prati pripadajući
        * test, a ne vrijednost iz obrasca.
        */
        $data['user_id'] = $test->user_id;

        /*
        * 6. VEZA S GLOBALNIM ORIGINALOM
        *
        * Ako je odgovor organizacijska kopija,
        * source_answer_id mora ostati isti.
        *
        * Korisnik ne može promijeniti izvorni
        * globalni odgovor kroz obični Edit.
        */
        $data['source_answer_id'] =
            $answer->source_answer_id;

        /*
        * 7. AKTIVNOST ODGOVORA
        *
        * Dopuštamo aktiviranje i deaktiviranje
        * odgovora bez fizičkog brisanja.
        *
        * Ako polje nije prisutno, zadržavamo
        * postojeću vrijednost.
        */
        $data['is_active'] =
            array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : (bool) $answer->is_active;

        /*
        * 8. OSTALE PODATKE NE MIJENJAMO
        *
        * Ostaju postojeća polja:
        * - tekst odgovora
        * - fotografija
        * - oznaka točnog odgovora.
        */
        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->previousUrl
            ?? static::getResource()::getUrl('index');
    }
}