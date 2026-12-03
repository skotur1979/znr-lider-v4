<?php

namespace App\Filament\Pages;

use App\Models\AttemptAnswer;
use App\Models\Test;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\OrganizationTestService;
use App\Services\TestSnapshotPhotoService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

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

    /**
     * Kontrolni otisak sadržaja testa
     * u trenutku kada ga kandidat otvori.
     *
     * Livewire ne smije dopustiti promjenu
     * ove vrijednosti kroz browser.
     */
    #[Locked]
    public string $testContentFingerprint = '';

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
        * Učitavamo autorizirani test.
        *
        * U novim rješavanjima koristimo:
        * - samo aktivna pitanja
        * - samo aktivne odgovore.
        *
        * Zadržavamo sve ostale podatke testa.
        */
        $this->test = $this->loadActiveTest(
            (int) $test->getKey()
        );

        /*
        * Pamtimo sadržaj testa u trenutku otvaranja.
        *
        * Kontrolni otisak uključuje:
        * - naziv i opis testa
        * - prag prolaznosti
        * - sva aktivna pitanja
        * - sve aktivne odgovore
        * - točne odgovore
        * - fotografije i način odabira.
        */
        $this->testContentFingerprint =
            $this->fingerprintForTest($this->test);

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
        * Prilikom predaje ponovno učitavamo
        * aktualno stanje testa iz baze.
        *
        * Učitavamo samo aktivna pitanja
        * i aktivne odgovore.
        *
        * Time se deaktivirani zapisi ne mogu
        * koristiti za novi rezultat.
        */
        $this->test = $this->loadActiveTest(
            (int) $this->test->getKey()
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
        * ZAŠTITA OD PROMJENE TESTA TIJEKOM RJEŠAVANJA
        *
        * Uspoređujemo sadržaj testa koji je kandidat
        * dobio pri otvaranju s aktualnim sadržajem
        * u bazi u trenutku predaje.
        *
        * Ako je administrator promijenio pitanje,
        * odgovor, oznaku točnosti, fotografiju,
        * aktivnost ili prag prolaznosti,
        * rezultat ne smijemo spremiti.
        */
        $currentFingerprint =
            $this->fingerprintForTest($this->test);

        if (
            $this->testContentFingerprint === ''
            || ! hash_equals(
                $this->testContentFingerprint,
                $currentFingerprint
            )
        ) {
            Notification::make()
                ->title('Test je izmijenjen tijekom rješavanja.')
                ->body(
                    'Sadržaj testa promijenjen je nakon '
                    . 'što ste ga otvorili. '
                    . 'Rezultat nije spremljen. '
                    . 'Ponovno otvorite test kako biste '
                    . 'riješili aktualnu verziju.'
                )
                ->danger()
                ->persistent()
                ->send();

            return;
        }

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
        * PROVJERA AKTIVNIH ODGOVORA
        *
        * Svako aktivno pitanje mora imati:
        * - barem jedan aktivan odgovor
        * - barem jedan aktivan točan odgovor.
        *
        * Ako pitanje dopušta samo jedan odgovor,
        * mora postojati točno jedan aktivan
        * točan odgovor.
        *
        * Tako sprječavamo rješavanje pitanja
        * koja više nemaju valjane odgovore.
        */
        $invalidQuestion = $this->test->questions
            ->first(function ($question): bool {
                $correctCount = $question->answers
                    ->where('is_correct', true)
                    ->count();

                return $question->answers->isEmpty()
                    || $correctCount === 0
                    || (
                        ! $question->visestruki_odgovori
                        && $correctCount !== 1
                    );
            });

        if ($invalidQuestion !== null) {
            Notification::make()
                ->title(
                    'Test nije spreman za rješavanje.'
                )
                ->body(
                    'Jedno od aktivnih pitanja nema '
                    . 'valjane aktivne odgovore. '
                    . 'Obratite se administratoru testa.'
                )
                ->danger()
                ->send();

            return;
        }

        /*
        * PROVJERA PRIPADNOSTI PITANJA
        *
        * Podaci dolaze iz Livewire zahtjeva.
        *
        * Ne dopuštamo odabire za pitanja
        * koja nisu dio aktualne aktivne
        * verzije testa.
        *
        * To uključuje:
        * - pitanja drugih testova
        * - pitanja drugih organizacija
        * - deaktivirana pitanja.
        */
        $allowedQuestionIds = $this->test->questions
            ->pluck('id')
            ->map(
                fn ($id): int => (int) $id
            );

        $submittedQuestionIds = collect(
            array_keys($this->odgovori)
        )
            ->map(
                fn ($id): int =>
                    is_numeric($id)
                        ? (int) $id
                        : 0
            );

        if (
            $submittedQuestionIds
                ->diff($allowedQuestionIds)
                ->isNotEmpty()
        ) {
            Notification::make()
                ->title(
                    'Odabir pitanja nije ispravan.'
                )
                ->body(
                    'Test je možda izmijenjen tijekom '
                    . 'rješavanja. Otvorite ga ponovno.'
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
            /*
             * Prije spremanja rezultata arhiviramo
             * sve fotografije iz snapshot podataka.
             *
             * Snapshot zatim sadrzi arhivske putanje,
             * neovisne o kasnijim izmjenama pitanja.
             *
             * Ako arhiviranje ne uspije, ne nastavljamo
             * sa spremanjem rezultata.
             */
            $testSnapshot = app(
                TestSnapshotPhotoService::class
            )->archiveSnapshot(
                $testSnapshot,
                $attemptOwnerId
            );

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
     * Provjera da je test dostupan prijavljenom
     * korisniku za novo rješavanje.
     *
     * OrganizationTestService centralno provjerava:
     *
     * - aktivnost korisničkog računa
     * - pravo pregleda testova
     * - tenant izolaciju
     * - pripadnost organizaciji
     * - organizacijsku kopiju globalnog testa
     * - arhiviranje
     * - skrivanje globalnih testova.
     *
     * Provjera se izvršava i prilikom otvaranja
     * testa i pri predaji rezultata.
     */
    private function authorizeTestForUser(
        Test $test,
        User $user
    ): void {
        abort_unless(
            $user->canAccessApplication()
            && app(OrganizationTestService::class)
                ->canSolve($test, $user),
            403
        );
    }
    /**
     * Dohvaća test sa samo aktivnim pitanjima
     * i aktivnim odgovorima.
     *
     * Ovu metodu pozivamo:
     * - pri otvaranju testa
     * - pri predaji testa.
     *
     * Tako koristimo jednaka pravila
     * za prikaz i izračun rezultata.
     *
     * Originalni zapisi u bazi ostaju
     * nepromijenjeni.
     */
    private function loadActiveTest(int $testId): Test
    {
        return Test::query()
            ->with([
                'questions' => function (
                    HasMany $query
                ): void {
                    $query
                        ->where('is_active', true)
                        ->orderBy('id')
                        ->with([
                            'answers' => function (
                                HasMany $answerQuery
                            ): void {
                                $answerQuery
                                    ->where(
                                        'is_active',
                                        true
                                    )
                                    ->orderBy('id');
                            },
                        ]);
                },
            ])
            ->findOrFail($testId);
    }

    /**
     * Inicijalizira Livewire state odgovora.
     */
    /**
     * Izračun kontrolnog otiska aktualnog sadržaja testa.
     *
     * Koristimo samo podatke koji utječu na sadržaj
     * ili pravila rješavanja.
     *
     * Pitanja i odgovori prethodno su učitani
     * metodom loadActiveTest(), sortirani po ID-u.
     *
     * Otisak se koristi isključivo za usporedbu.
     * Ne mijenja postojeći test_snapshot niti
     * način spremanja povijesnog rezultata.
     */
    private function fingerprintForTest(Test $test): string
    {
        $content = [
            'test' => [
                'id' => (int) $test->getKey(),

                'naziv' => (string) $test->naziv,

                'opis' => (string) ($test->opis ?? ''),

                'minimalni_prolaz' =>
                    (float) ($test->minimalni_prolaz ?? 75),
            ],

            'questions' => $test->questions
                ->map(function ($question): array {
                    return [
                        'id' => (int) $question->getKey(),

                        'tekst' => (string) $question->tekst,

                        'slika_path' => $question->slika_path,

                        'visestruki_odgovori' =>
                            (bool) $question->visestruki_odgovori,

                        'answers' => $question->answers
                            ->map(function ($answer): array {
                                return [
                                    'id' => (int) $answer->getKey(),

                                    'tekst' =>
                                        (string) $answer->tekst,

                                    'slika_path' =>
                                        $answer->slika_path,

                                    'is_correct' =>
                                        (bool) $answer->is_correct,
                                ];
                            })
                            ->values()
                            ->all(),
                    ];
                })
                ->values()
                ->all(),
        ];

        return hash(
            'sha256',
            json_encode(
                $content,
                JSON_UNESCAPED_UNICODE
                    | JSON_UNESCAPED_SLASHES
                    | JSON_THROW_ON_ERROR
            )
        );
    }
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
