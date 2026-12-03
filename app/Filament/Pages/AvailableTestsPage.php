<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Tests\TestResource;
use App\Models\Test;
use App\Services\OrganizationTestService;
use BackedEnum;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class AvailableTestsPage extends Page
{
    protected string $view =
        'filament.pages.available-tests-page';

    protected static string|UnitEnum|null $navigationGroup =
        'Testiranje';

    protected static ?string $navigationLabel =
        'Riješi testove';

    protected static BackedEnum|string|null $navigationIcon =
        'heroicon-o-clipboard-document-check';

    protected static ?int $navigationSort = 95;

    protected static ?string $title =
        'Dostupni testovi';

    public static function getNavigationBadge(): ?string
    {
        if (! Auth::check()) {
            return null;
        }

        return (string) static::getAvailableTestsQuery()
            ->count();
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    protected function getViewData(): array
    {
        /*
        * Pristup stranici samo za
        * autentificiranog korisnika.
        */
        abort_unless(
            Auth::check(),
            401
        );

        $user = Auth::user();

        /*
        * Dodatna provjera:
        * - korisnički račun mora biti aktivan
        * - mora imati pristup aplikaciji
        * - mora imati pravo pregleda testova.
        */
        abort_unless(
            $user !== null
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'view'
            ),
            403
        );

        /*
        * Dohvaćamo isključivo testove
        * dostupne prijavljenoj organizaciji.
        *
        * Ako organizacija ima prilagođenu
        * verziju globalnog testa, prikazuje
        * se samo organizacijska verzija.
        *
        * Brojimo samo aktivna pitanja.
        *
        * Zadržavamo naziv questions_count
        * koji koristi postojeći Blade prikaz.
        */
        $tests = static::getAvailableTestsQuery()
            ->withCount([
                'questions as questions_count' =>
                    fn (Builder $query) =>
                        $query->where(
                            'is_active',
                            true
                        ),
            ])
            ->orderBy('naziv')
            ->get();

        return compact('tests');
    }
    /**
     * Testovi dostupni trenutnom korisniku
     * za novo rješavanje.
     *
     * SUPERADMIN:
     * - vidi originalne globalne testove
     * - ne vidi organizacijske kopije
     *
     * GLAVNI KORISNIK I PODKORISNICI:
     * - vide dopuštene globalne testove
     * - vide testove svoje organizacije
     * - vide prilagođene organizacijske kopije
     *
     * KADA POSTOJI ORGANIZACIJSKA KOPIJA:
     * - globalni original se ne prikazuje
     * - prikazuje se samo organizacijska verzija
     *
     * NE PRIKAZUJEMO:
     * - arhivirane testove
     * - globalne testove skrivene za organizaciju
     * - testove drugih organizacija
     *
     * Sva pravila centralizirana su u
     * OrganizationTestService.
     */
    public static function getAvailableTestsQuery(): Builder
    {
        $query = Test::query();

        $user = Auth::user();

        /*
        * Korisnik mora imati pristup
        * aplikaciji i pravo pregleda testova.
        *
        * Ako nema pristup, upit ne smije
        * vratiti nijedan test.
        */
        if (
            ! $user
            || ! $user->canAccessApplication()
            || ! $user->hasModulePermission(
                'tests',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        /*
        * OrganizationTestService::availableQuery()
        * već uključuje:
        *
        * - tenant izolaciju
        * - globalne originale
        * - organizacijske kopije
        * - zamjenu originala kopijom
        * - isključivanje arhiviranih testova
        * - organizacijsko skrivanje testova.
        */
        return app(
            OrganizationTestService::class
        )->availableQuery($user);

        }
}