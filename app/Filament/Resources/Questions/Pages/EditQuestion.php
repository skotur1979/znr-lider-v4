<?php

namespace App\Filament\Resources\Questions\Pages;

use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Tests\TestResource;
use App\Models\Question;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditQuestion extends EditRecord
{
    protected static string $resource = QuestionResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = Auth::user();

        $question = $this->record;

        /*
        * Serverska provjera uređivanja.
        *
        * Nije dovoljno da je korisnik
        * uspio otvoriti obrazac.
        *
        * Pravo uređivanja ponovno se provjerava
        * prije spremanja promjena.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && $question instanceof Question
            && QuestionResource::canEdit($question),
            403
        );

        /*
        * Dohvaćamo izvorni test kojem
        * pitanje trenutačno pripada.
        */
        $question->loadMissing('test');

        $test = $question->test;

        abort_unless(
            $test !== null
            && TestResource::canManageTest($test),
            403
        );

        /*
        * Pitanje ostaje u postojećem testu.
        *
        * Ne dopuštamo promjenu test_id
        * kroz uređivanje jer bi to moglo
        * narušiti:
        *
        * - vezu s globalnim originalom
        * - organizacijske kopije
        * - povezanost s povijesnim pokušajima.
        *
        * Eventualna promjena test_id koju
        * korisnik pošalje kroz Livewire
        * zanemaruje se.
        */
        $data['test_id'] = $question->test_id;

        /*
        * Ownership uvijek prati
        * pripadajući test.
        */
        $data['user_id'] = $test->user_id;

        /*
        * Veza s originalnim globalnim
        * pitanjem ne smije se mijenjati
        * kroz obični Edit obrazac.
        */
        $data['source_question_id'] =
            $question->source_question_id;

        /*
        * Zadržavamo mogućnost aktiviranja
        * i deaktiviranja pitanja.
        *
        * Ako is_active nije prisutan
        * u podacima obrasca, zadržavamo
        * postojeću vrijednost.
        */
        $data['is_active'] =
            array_key_exists('is_active', $data)
                ? (bool) $data['is_active']
                : (bool) $question->is_active;

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->previousUrl
            ?? static::getResource()::getUrl('index');
    }
}