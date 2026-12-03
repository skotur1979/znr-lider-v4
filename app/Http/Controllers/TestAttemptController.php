<?php

namespace App\Http\Controllers;

use App\Models\TestAttempt;
use Illuminate\Support\Facades\Auth;
use Mpdf\Mpdf;

class TestAttemptController
{
    public function show(TestAttempt $attempt)
    {
        $this->authorizeAttempt($attempt);

        /*
         * Povijesni sadržaj testa, pitanja i odgovora
         * nalazi se u test_snapshot.
         *
         * Ne učitavamo aktualni test/questions/answers jer
         * njihove kasnije izmjene ne smiju utjecati na
         * povijesni prikaz rezultata.
         */
        $attempt->load('user');

        return view(
            'test-result.show',
            compact('attempt')
        );
    }

    public function downloadPdf(TestAttempt $attempt)
    {
        $this->authorizeAttempt($attempt);

        /*
         * PDF također koristi isključivo test_snapshot
         * za povijesni sadržaj testa.
         */
        $attempt->load('user');

        $mpdf = new Mpdf([
            'tempDir' => storage_path('app/temp'),
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_top' => 10,
            'margin_bottom' => 10,
            'margin_left' => 10,
        ]);

        /*
         * Fotografije prosljeđujemo mPDF-u izvan HTML-a.
         * Blade koristi mPDF imageVars umjesto Base64 u src.
         */
        $html = view(
            'test-result.pdf',
            compact('attempt', 'mpdf')
        )->render();

        $mpdf->WriteHTML($html);

        return response(
            $mpdf->Output('', 'S'),
            200,
            [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' =>
                    'inline; filename="test-attempt-'
                    . $attempt->id
                    . '.pdf"',
            ]
        );
    }
    /**
     * Serverska autorizacija prikaza
     * povijesnog rezultata i preuzimanja PDF-a.
     *
     * Ovu metodu pozivaju:
     * - show()
     * - downloadPdf()
     *
     * Korisnički ID iz URL-a nije dovoljan
     * za pristup rezultatu.
     */
    private function authorizeAttempt(TestAttempt $attempt): void
    {
        $user = Auth::user();

        /*
        * Provjera autentifikacije, aktivnosti
        * računa i prava pregleda rezultata.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'test_attempts',
                'view'
            ),
            403
        );

        /*
        * SUPERADMIN
        *
        * Može pregledati povijesne rezultate
        * originalnih globalnih testova.
        *
        * Rezultati organizacijskih kopija
        * i vlastitih organizacijskih testova
        * nisu dostupni.
        *
        * Ako povezani test ne postoji,
        * pristup se također odbija.
        */
        if ($user->isSuperAdmin()) {
            abort_unless(
                $attempt->test()
                    ->whereNull('user_id')
                    ->exists(),
                403
            );

            return;
        }

        /*
        * GLAVNI KORISNIK I PODKORISNICI
        *
        * Rezultat mora imati vlasnika
        * i pripadati organizaciji
        * prijavljenog korisnika.
        *
        * Podkorisnici dijele ownerId
        * glavnog korisnika organizacije.
        *
        * Povijesni rezultati bez user_id
        * ne otkrivaju se organizacijama.
        */
        abort_unless(
            $attempt->user_id !== null
            && (int) $attempt->user_id ===
                (int) $user->ownerId(),
            403
        );
    }
}