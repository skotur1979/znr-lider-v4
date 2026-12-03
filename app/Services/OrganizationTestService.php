<?php

namespace App\Services;

use App\Models\Test;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrganizationTestService
{
    /**
     * ID glavnog korisnika organizacije
     * i ID-evi svih njegovih podkorisnika.
     *
     * Uključujemo podkorisnike radi kompatibilnosti
     * sa starijim organizacijskim zapisima.
     */
    /**
     * ID glavnog korisnika organizacije
     * i ID-evi svih njegovih podkorisnika.
     *
     * Uključujemo i soft-deleted korisnike
     * zbog kompatibilnosti sa starijim
     * testovima koji su mogli biti spremljeni
     * izravno na ID podkorisnika.
     *
     * Ovo ne daje arhiviranim korisnicima
     * pravo prijave ili korištenja aplikacije.
     */
    public function organizationUserIds(User $user): array
    {
        $ownerId = (int) $user->ownerId();

        return User::withTrashed()
            ->where(function (Builder $query) use ($ownerId): void {
                $query
                    ->where('id', $ownerId)
                    ->orWhere(
                        'parent_user_id',
                        $ownerId
                    );
            })
            ->pluck('id')
            ->map(
                fn ($id): int => (int) $id
            )
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Testovi koje organizacija može vidjeti
     * u administracijskom dijelu.
     *
     * Kada postoji organizacijska kopija,
     * globalni original više se ne prikazuje
     * toj organizaciji kao zasebni test.
     *
     * Superadmin vidi samo globalne originale.
     */
    /**
     * Testovi koje korisnik smije vidjeti
     * u administracijskom dijelu.
     *
     * SUPERADMIN:
     * - samo globalni originali.
     *
     * ORGANIZACIJA:
     * - vlastiti testovi
     * - organizacijske kopije
     * - globalni originali koji još
     *   nisu prilagođeni.
     *
     * Ako je globalni test prilagođen,
     * original se ne prikazuje kao
     * dodatni zasebni test.
     *
     * Pristup aplikaciji i ovlast pregleda
     * provjeravaju se unutar servisa.
     */
    public function managementQuery(User $user): Builder
    {
        $query = Test::query();

        /*
        * Neaktivni, arhivirani ili neovlašteni
        * korisnici ne smiju dohvaćati testove.
        */
        if (
            ! $user->canAccessApplication()
            || ! $user->hasModulePermission(
                'tests',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        /*
        * Superadmin upravlja samo
        * globalnim originalima.
        */
        if ($user->isSuperAdmin()) {
            return $query->whereNull('user_id');
        }

        /*
        * Ne dopuštamo nepoznate
        * ili neispravne korisničke uloge.
        */
        if (
            ! $user->isOrgAdmin()
            && ! $user->isOrgUser()
        ) {
            return $query->whereRaw('1 = 0');
        }

        $ids = $this->organizationUserIds($user);

        /*
        * Organizacijski testovi ostaju vidljivi
        * i kada potječu od starijih podkorisnika.
        *
        * Globalni original prikazujemo
        * samo ako organizacija još nema kopiju.
        */
        return $query->where(
            function (Builder $query) use ($ids): void {
                $query
                    ->whereIn('user_id', $ids)

                    ->orWhere(
                        function (Builder $global) use ($ids): void {
                            $global
                                ->whereNull('user_id')
                                ->whereNotIn(
                                    'id',
                                    Test::query()
                                        ->select('source_test_id')
                                        ->whereIn(
                                            'user_id',
                                            $ids
                                        )
                                        ->whereNotNull(
                                            'source_test_id'
                                        )
                                );
                        }
                    );
            }
        );
    }

    /**
     * Testovi dostupni za novo rješavanje.
     *
     * Ne prikazujemo arhivirane testove
     * niti globalne testove koje je
     * organizacija namjerno sakrila.
     */
    public function availableQuery(User $user): Builder
    {
        $query = $this->managementQuery($user)
            ->where('is_archived', false);

        if (! $user->isSuperAdmin()) {
            $query->whereNotIn(
                'id',
                DB::table('organization_hidden_tests')
                    ->select('test_id')
                    ->where(
                        'organization_user_id',
                        (int) $user->ownerId()
                    )
            );
        }

        return $query;
    }

    /**
     * Provjera dostupnosti testa prije rješavanja.
     *
     * Istu metodu kasnije povezujemo
     * s TestFormPage.php.
     */
    public function canSolve(Test $test, User $user): bool
    {
        return $user->hasModulePermission('tests', 'view')
            && $this->availableQuery($user)
                ->whereKey($test->getKey())
                ->exists();
    }

    /**
     * Automatski izrađuje organizacijsku
     * kopiju globalnog testa pri prvoj prilagodbi.
     *
     * Kopiraju se:
     * - test
     * - sva pitanja
     * - svi odgovori
     * - oznake točnih odgovora
     * - postojeće fotografije
     *
     * Globalni original ostaje nepromijenjen.
     */
    public function copyGlobal(
        Test $source,
        User $actor,
        string $module = 'tests'
    ): Test {
        abort_unless(
            in_array(
                $module,
                ['tests', 'questions', 'answers'],
                true
            )
            && ! $actor->isSuperAdmin()
            && (
                $actor->isOrgAdmin()
                || $actor->isOrgUser()
            )
            && $actor->canAccessApplication()
            && $actor->hasModulePermission(
                $module,
                'update'
            )
            && $actor->hasModulePermission(
                'tests',
                'view'
            ),
            403
        );

        $ownerId = (int) $actor->ownerId();

        $createdPaths = [];

        try {
            return DB::transaction(function () use (
                $source,
                $ownerId,
                $actor,
                &$createdPaths
            ): Test {
                /*
                 * Zaključavanje globalnog testa
                 * sprečava stvaranje dviju kopija
                 * istodobnim zahtjevima.
                 */
                $original = Test::query()
                    ->whereNull('user_id')
                    ->lockForUpdate()
                    ->findOrFail($source->getKey());

                abort_if($original->is_archived, 403);

                /*
                 * Ako organizacija već ima kopiju,
                 * vraćamo postojeći test.
                 */
                $existing = Test::query()
                    ->where('user_id', $ownerId)
                    ->where(
                        'source_test_id',
                        $original->getKey()
                    )
                    ->first();

                if ($existing) {
                    return $existing;
                }
                /*
                * Završna provjera dostupnosti originala.
                *
                * Korisnik mora imati pravo pregleda
                * globalnog testa iz kojeg nastaje kopija.
                *
                * Provjeru izvršavamo unutar transakcije,
                * nakon zaključavanja originalnog testa.
                *
                * Ako organizacijska kopija već postoji,
                * prethodni blok vraća tu istu kopiju
                * i ne stvara duplikat.
                */
                abort_unless(
                    $this->managementQuery($actor)
                        ->whereKey($original->getKey())
                        ->exists(),
                    403
                );
                /*
                 * KOPIRANJE TESTA
                 */
                $copy = $original->replicate();

                $copy->user_id = $ownerId;

                $copy->source_test_id =
                    $original->getKey();

                $copy->is_archived = false;

                $copy->sifra = $this->uniqueCopyCode(
                    $original,
                    $ownerId
                );

                $copy->save();

                /*
                 * KOPIRANJE PITANJA
                 */
                foreach (
                    $original->questions()
                        ->orderBy('id')
                        ->lockForUpdate()
                        ->get() as $question
                ) {
                    $newQuestion = $question->replicate();

                    $newQuestion->user_id = $ownerId;

                    $newQuestion->test_id = $copy->getKey();

                    $newQuestion->source_question_id =
                        $question->getKey();

                    $newQuestion->slika_path =
                        $this->copyPicture(
                            $question->slika_path,
                            'questions',
                            $ownerId,
                            $createdPaths
                        );

                    $newQuestion->save();

                    /*
                     * KOPIRANJE ODGOVORA
                     */
                    foreach (
                        $question->answers()
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->get() as $answer
                    ) {
                        $newAnswer = $answer->replicate();

                        $newAnswer->user_id = $ownerId;

                        $newAnswer->question_id =
                            $newQuestion->getKey();

                        $newAnswer->source_answer_id =
                            $answer->getKey();

                        $newAnswer->slika_path =
                            $this->copyPicture(
                                $answer->slika_path,
                                'answers',
                                $ownerId,
                                $createdPaths
                            );

                        $newAnswer->save();
                    }
                }

                return $copy;
            });
        } catch (\Throwable $e) {
            /*
             * Ako kopiranje ili spremanje ne uspije,
             * transakcija poništava bazu.
             *
             * Dodatno uklanjamo samo nove fotografije
             * koje su nastale tijekom neuspjelog kopiranja.
             *
             * Originalne fotografije nikada ne brišemo.
             */
            foreach ($createdPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Generiranje zasebne šifre
     * za organizacijsku kopiju.
     *
     * Original zadržava svoju šifru.
     */
    private function uniqueCopyCode(
        Test $source,
        int $ownerId
    ): string {
        $base = 'ORG'
            . $ownerId
            . '-G'
            . $source->getKey();

        $code = $base;

        $number = 1;

        while (
            Test::query()
                ->where('sifra', $code)
                ->exists()
        ) {
            $code = $base . '-' . $number++;
        }

        return $code;
    }

    /**
     * Kopiranje fotografija globalnih pitanja
     * i odgovora na zasebne putanje organizacije.
     *
     * Postojeće fotografije ostaju netaknute.
     */
    private function copyPicture(
        ?string $path,
        string $folder,
        int $ownerId,
        array &$createdPaths
    ): ?string {
        if (blank($path)) {
            return null;
        }

        $path = trim($path);

        $disk = Storage::disk('public');

        /*
         * Ako stara datoteka fizički više ne postoji,
         * zadržavamo povijesnu putanju.
         */
        if (! $disk->exists($path)) {
            return $path;
        }

        $extension = pathinfo(
            $path,
            PATHINFO_EXTENSION
        );

        $newPath = $folder
            . '/organizations/'
            . $ownerId
            . '/'
            . Str::uuid()
            . (
                $extension !== ''
                    ? '.' . $extension
                    : ''
            );

        if (! $disk->copy($path, $newPath)) {
            $disk->delete($newPath);

            throw ValidationException::withMessages([
                'test' =>
                    'Fotografiju pitanja ili odgovora nije moguće kopirati.',
            ]);
        }

        $createdPaths[] = $newPath;

        return $newPath;
    }

    /**
     * Skrivanje globalnog testa
     * samo za jednu organizaciju.
     */
    public function hideGlobal(Test $test, User $user): void
    {
        abort_unless(
            $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'update'
            )
            && $test->user_id === null,
            403
        );

        DB::table('organization_hidden_tests')
            ->insertOrIgnore([
                'organization_user_id' =>
                    (int) $user->ownerId(),

                'test_id' => $test->getKey(),

                'created_at' => now(),

                'updated_at' => now(),
            ]);
    }

    /**
     * Vraćanje skrivenog globalnog testa.
     */
    public function unhideGlobal(Test $test, User $user): void
    {
        abort_unless(
            $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'update'
            )
            && $test->user_id === null,
            403
        );

        DB::table('organization_hidden_tests')
            ->where(
                'organization_user_id',
                (int) $user->ownerId()
            )
            ->where('test_id', $test->getKey())
            ->delete();
    }
}
