<?php

namespace App\Filament\Pages;

use App\Models\AttemptAnswer;
use App\Models\Test;
use App\Models\TestAttempt;
use App\Models\User;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class TestFormPage extends Page
{
    protected string $view = 'filament.pages.test-form-page';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $slug = 'testovi/{test}';

    protected static ?string $title = 'Rješavanje testa';

    public Test $test;

    public string $ime_prezime = '';

    public string $oib = '';

    public string $radno_mjesto = '';

    public ?string $datum_rodjenja = null;

    public array $odgovori = [];

    public bool $submitted = false;

    public ?float $rezultat = null;

    public bool $prolaz = false;

    public function mount(Test $test): void
    {
        $user = Auth::user();

        abort_unless(
            $user instanceof User,
            401
        );

        /*
         * Provjeravamo smije li trenutni korisnik
         * koristiti odabrani test.
         */
        $this->authorizeTestForUser(
            $test,
            $user
        );

        /*
         * Učitavamo samo test koji je korisnik
         * prethodno autoriziran koristiti.
         */
        $this->test = $test->load(
            'questions.answers'
        );

        /*
         * Podaci kandidata unose se ručno.
         */
        $this->ime_prezime = '';
        $this->oib = '';
        $this->radno_mjesto = '';
        $this->datum_rodjenja = null;

        /*
         * Pripremamo strukturu odgovora
         * za sva pitanja testa.
         */
        $this->initializeAnswers();
    }

    public function submit(): void
    {
        $user = Auth::user();

        abort_unless(
            $user instanceof User,
            401
        );

        /*
         * Test ponovno dohvaćamo iz baze.
         *
         * Ne oslanjamo se na stanje Livewire modela
         * koje je učitano prilikom mount() metode.
         */
        $this->test = Test::query()
            ->with('questions.answers')
            ->findOrFail(
                $this->test->id
            );

        /*
         * Autorizaciju ponavljamo i pri submitu.
         *
         * Time štitimo submit čak i ako se pokušava
         * manipulirati Livewire zahtjevom ili je
         * ownership testa u međuvremenu promijenjen.
         */
        $this->authorizeTestForUser(
            $this->test,
            $user
        );

        /*
         * Test bez pitanja ne smije generirati
         * rezultat testiranja.
         */
        if ($this->test->questions->isEmpty()) {
            Notification::make()
                ->title(
                    'Test nema pitanja.'
                )
                ->body(
                    'Test trenutno nije moguće poslati.'
                )
                ->danger()
                ->send();

            return;
        }

        /*
         * Validacija podataka kandidata.
         */
        $this->validate(
            [
                'ime_prezime' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'oib' => [
                    'required',
                    'digits:11',
                ],

                'radno_mjesto' => [
                    'nullable',
                    'string',
                    'max:255',
                ],

                'datum_rodjenja' => [
                    'nullable',
                    'date',
                ],
            ],
            [
                'ime_prezime.required' =>
                    'Ime i prezime je obavezno.',

                'oib.required' =>
                    'OIB je obavezan.',

                'oib.digits' =>
                    'OIB mora sadržavati točno 11 znamenki.',

                'datum_rodjenja.date' =>
                    'Datum rođenja nije ispravan.',
            ]
        );

        /*
         * Provjeravamo jesu li odgovorena sva pitanja.
         */
        $unanswered = $this->test->questions
            ->filter(
                function ($question): bool {
                    $selected =
                        $this->odgovori[$question->id]
                        ?? null;

                    if ($question->visestruki_odgovori) {
                        return ! collect(
                            is_array($selected)
                                ? $selected
                                : []
                        )
                            ->filter(
                                fn ($value): bool =>
                                    (bool) $value
                            )
                            ->count();
                    }

                    return empty($selected);
                }
            );

        if ($unanswered->isNotEmpty()) {
            Notification::make()
                ->title(
                    'Niste odgovorili na sva pitanja.'
                )
                ->danger()
                ->send();

            return;
        }

        /*
         * Sve vrijednosti rezultata računamo
         * isključivo na backendu.
         */
        $bodovi = 0;

        $ukupnoPitanja =
            $this->test->questions->count();

        /*
         * AttemptAnswer retci koji će se spremiti
         * nakon kreiranja TestAttempt zapisa.
         */
        $rows = [];

        /*
         * Snapshot svih pitanja i odgovora.
         *
         * Čuva se trajno uz TestAttempt kako kasnije
         * uređivanje testa ne bi promijenilo povijest.
         */
        $snapshotQuestions = [];

        foreach (
            $this->test->questions
            as $pitanje
        ) {
            /*
             * Svi odgovori koje ovo pitanje stvarno ima.
             *
             * Ovo je security whitelist.
             */
            $allowedAnswerIds = $pitanje->answers
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->values();

            /*
             * ID-evi točnih odgovora prema stanju
             * spremljenom na serveru.
             */
            $tocni = $pitanje->answers
                ->where('is_correct', true)
                ->pluck('id')
                ->map(
                    fn ($id): int =>
                        (int) $id
                )
                ->sort()
                ->values();

            /*
             * ID-evi odgovora koje je kandidat odabrao.
             *
             * Podaci dolaze iz Livewire requesta,
             * zato ih ne smijemo smatrati pouzdanima.
             */
            if ($pitanje->visestruki_odgovori) {
                $rawSelected =
                    $this->odgovori[$pitanje->id]
                    ?? [];

                /*
                 * Manipulirani payload može poslati
                 * vrijednost koja nije array.
                 */
                if (! is_array($rawSelected)) {
                    Notification::make()
                        ->title(
                            'Odabir odgovora nije ispravan.'
                        )
                        ->danger()
                        ->send();

                    return;
                }

                $selectedIds = collect(
                    $rawSelected
                )
                    ->filter(
                        fn ($value): bool =>
                            (bool) $value
                    )
                    ->keys()
                    ->map(
                        fn ($id): int =>
                            (int) $id
                    )
                    ->filter(
                        fn (int $id): bool =>
                            $id > 0
                    )
                    ->unique()
                    ->sort()
                    ->values();
            } else {
                $selectedId = (int) (
                    $this->odgovori[$pitanje->id]
                    ?? 0
                );

                $selectedIds = collect([
                    $selectedId,
                ])
                    ->filter(
                        fn (int $id): bool =>
                            $id > 0
                    )
                    ->unique()
                    ->values();
            }

            /*
             * KRITIČNA SECURITY PROVJERA
             *
             * Svaki odabrani answer_id mora stvarno
             * pripadati trenutnom pitanju.
             *
             * Time sprječavamo manipulaciju Livewire
             * payloadom i slanje answer_id iz:
             * - drugog pitanja
             * - drugog testa
             * - druge organizacije
             */
            $invalidAnswerIds =
                $selectedIds->diff(
                    $allowedAnswerIds
                );

            if ($invalidAnswerIds->isNotEmpty()) {
                Notification::make()
                    ->title(
                        'Odabir odgovora nije ispravan.'
                    )
                    ->body(
                        'Jedan ili više odabranih odgovora ne pripada ovom pitanju.'
                    )
                    ->danger()
                    ->send();

                return;
            }

            /*
             * Dodatna zaštita:
             * pitanje ipak mora imati odabrani odgovor.
             */
            if ($selectedIds->isEmpty()) {
                Notification::make()
                    ->title(
                        'Niste odgovorili na sva pitanja.'
                    )
                    ->danger()
                    ->send();

                return;
            }

            /*
             * SNAPSHOT ODGOVORA
             *
             * selected se postavlja isključivo prema
             * prethodno validiranom skupu odgovora.
             *
             * Čuvamo:
             * - tekst odgovora
             * - sliku
             * - je li odgovor bio točan
             * - je li ga kandidat odabrao
             */
            $snapshotAnswers = $pitanje->answers
                ->map(
                    function ($answer) use (
                        $selectedIds
                    ): array {
                        return [
                            'id' =>
                                (int) $answer->id,

                            'tekst' =>
                                $answer->tekst,

                            'slika_path' =>
                                $answer->slika_path,

                            'is_correct' =>
                                (bool) $answer
                                    ->is_correct,

                            'selected' =>
                                $selectedIds
                                    ->contains(
                                        (int) $answer->id
                                    ),
                        ];
                    }
                )
                ->values()
                ->all();

            /*
             * SNAPSHOT PITANJA
             */
            $snapshotQuestions[] = [
                'id' =>
                    (int) $pitanje->id,

                'tekst' =>
                    $pitanje->tekst,

                'slika_path' =>
                    $pitanje->slika_path,

                'visestruki_odgovori' =>
                    (bool) $pitanje
                        ->visestruki_odgovori,

                'answers' =>
                    $snapshotAnswers,
            ];

            /*
             * Pitanje vrijedi jedan bod samo kada je
             * odabran točno cijeli skup točnih odgovora.
             *
             * Kod višestrukih odgovora nije dovoljno
             * odabrati samo dio točnih odgovora.
             */
            if (
                $tocni->count() > 0
                && $tocni->all()
                    === $selectedIds
                        ->sort()
                        ->values()
                        ->all()
            ) {
                $bodovi++;
            }

            /*
             * Spremamo samo prethodno validirane
             * odgovore koji pripadaju pitanju.
             */
            foreach ($selectedIds as $answerId) {
                $rows[] = [
                    'test_attempt_id' => 0,

                    'question_id' =>
                        (int) $pitanje->id,

                    'answer_id' =>
                        (int) $answerId,
                ];
            }
        }

        /*
         * Zamrznuto stanje cijelog testa
         * u trenutku kada kandidat predaje test.
         *
         * Kasnija izmjena:
         * - naziva testa
         * - opisa
         * - minimalnog prolaza
         * - pitanja
         * - odgovora
         * - točnih odgovora
         *
         * ne smije promijeniti povijesni rezultat.
         */
        $testSnapshot = [
            'schema_version' => 1,

            'test' => [
                'id' =>
                    (int) $this->test->id,

                'naziv' =>
                    $this->test->naziv,

                'sifra' =>
                    $this->test->sifra,

                'opis' =>
                    $this->test->opis,

                'minimalni_prolaz' =>
                    (int) (
                        $this->test
                            ->minimalni_prolaz
                        ?? 75
                    ),
            ],

            'questions' =>
                $snapshotQuestions,
        ];

        /*
         * Rezultat se računa isključivo na serveru.
         */
        $postotak =
            $ukupnoPitanja > 0
                ? round(
                    (
                        $bodovi
                        / $ukupnoPitanja
                    ) * 100,
                    2
                )
                : 0.0;

        $prolaz =
            $postotak >=
            (float) (
                $this->test
                    ->minimalni_prolaz
                ?? 75
            );

        /*
         * Multi-tenant ownership pokušaja:
         *
         * organizacijski korisnik:
         * user_id = ownerId()
         *
         * superadmin:
         * user_id = njegov vlastiti ID
         *
         * user_id se nikada ne prihvaća
         * iz korisničkog requesta.
         */
        $attemptOwnerId =
            $user->isSuperAdmin()
                ? (int) $user->id
                : (int) $user->ownerId();

        try {
            DB::transaction(
                function () use (
                    $postotak,
                    $prolaz,
                    $bodovi,
                    $attemptOwnerId,
                    $rows,
                    $testSnapshot
                ): void {
                    /*
                     * TestAttempt i njegovi odabrani
                     * odgovori moraju se spremiti
                     * kao jedna atomska operacija.
                     */
                    $attempt = new TestAttempt([
                        'user_id' =>
                            $attemptOwnerId,

                        'test_id' =>
                            $this->test->id,

                        'ime_prezime' =>
                            trim(
                                $this->ime_prezime
                            ),

                        'radno_mjesto' =>
                            filled(
                                $this->radno_mjesto
                            )
                                ? trim(
                                    $this
                                        ->radno_mjesto
                                )
                                : null,

                        'datum_rodjenja' =>
                            $this->datum_rodjenja,

                        'bodovi_osvojeni' =>
                            $bodovi,

                        'oib' =>
                            $this->oib,

                        'rezultat' =>
                            $postotak,

                        'prolaz' =>
                            $prolaz,
                    ]);

                    /*
                     * Snapshot namjerno nije u $fillable.
                     *
                     * Postavljamo ga eksplicitno na backendu
                     * tako da ga korisnik ili budući API
                     * ne mogu poslati kroz mass assignment.
                     */
                    $attempt->test_snapshot =
                        $testSnapshot;

                    $attempt->save();

                    /*
                     * Spremamo svaki odabrani odgovor
                     * povezan s upravo kreiranim pokušajem.
                     */
                    if (! empty($rows)) {
                        $attemptRows = collect(
                            $rows
                        )
                            ->map(
                                function (
                                    array $row
                                ) use (
                                    $attempt
                                ): array {
                                    $row[
                                        'test_attempt_id'
                                    ] = $attempt->id;

                                    return $row;
                                }
                            )
                            ->all();

                        AttemptAnswer::insert(
                            $attemptRows
                        );
                    }
                }
            );

            $this->rezultat =
                $postotak;

            $this->prolaz =
                $prolaz;

            $this->submitted =
                true;

            Notification::make()
                ->title(
                    'Test je uspješno poslan.'
                )
                ->success()
                ->send();
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(
                    'Dogodila se greška prilikom spremanja testa.'
                )
                ->body(
                    'Rezultat testa nije spremljen. Pokušajte ponovno.'
                )
                ->danger()
                ->send();
        }
    }

    /**
     * Provjera smije li trenutni korisnik
     * otvoriti i riješiti određeni test.
     *
     * Superadmin:
     * - može koristiti sve testove
     *
     * Organizacijski korisnik:
     * - globalne testove
     * - test glavnog korisnika organizacije
     * - legacy test eventualno spremljen na podkorisnika
     */
    private function authorizeTestForUser(
        Test $test,
        User $user
    ): void {
        if ($user->isSuperAdmin()) {
            return;
        }

        $ownerId =
            (int) $user->ownerId();

        $organizationUserIds = User::query()
            ->where(
                'id',
                $ownerId
            )
            ->orWhere(
                'parent_user_id',
                $ownerId
            )
            ->pluck('id')
            ->map(
                fn ($id): int =>
                    (int) $id
            )
            ->values()
            ->all();

        $canUseTest =
            $test->user_id === null
            || in_array(
                (int) $test->user_id,
                $organizationUserIds,
                true
            );

        abort_unless(
            $canUseTest,
            403
        );
    }

    /**
     * Inicijalizira Livewire state odgovora.
     */
    private function initializeAnswers(): void
    {
        $this->odgovori = [];

        foreach (
            $this->test->questions
            as $question
        ) {
            if ($question->visestruki_odgovori) {
                $this->odgovori[
                    $question->id
                ] = [];

                foreach (
                    $question->answers
                    as $answer
                ) {
                    $this->odgovori[
                        $question->id
                    ][
                        $answer->id
                    ] = false;
                }

                continue;
            }

            $this->odgovori[
                $question->id
            ] = null;
        }
    }
}
