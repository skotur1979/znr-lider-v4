<?php

namespace App\Filament\Pages;

use App\Filament\Resources\Tests\TestResource;
use App\Models\Test;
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
        abort_unless(
            Auth::check(),
            401
        );

        $tests = static::getAvailableTestsQuery()
            ->withCount('questions')
            ->orderBy('naziv')
            ->get();

        return compact('tests');
    }

    /**
     * Testovi dostupni trenutnom korisniku za rješavanje.
     *
     * Superadmin:
     * - vidi sve testove
     *
     * Organizacijski korisnik:
     * - vidi globalne testove
     * - vidi testove svoje organizacije
     * - vidi legacy testove eventualno spremljene
     *   na glavnog korisnika ili podkorisnika iste organizacije
     */
    public static function getAvailableTestsQuery(): Builder
    {
        $query = Test::query();

        $user = Auth::user();

        if (! $user) {
            return $query->whereRaw(
                '1 = 0'
            );
        }

        if ($user->isSuperAdmin()) {
            return $query;
        }

        $userIds =
            TestResource::organizationUserIds();

        return $query->where(
            function (
                Builder $query
            ) use (
                $userIds
            ): void {
                $query
                    ->whereNull(
                        'user_id'
                    )
                    ->orWhereIn(
                        'user_id',
                        $userIds
                    );
            }
        );
    }
}