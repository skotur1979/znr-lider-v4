<?php

namespace App\Filament\Resources\Tests;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Tests\Pages;
use App\Filament\Resources\Tests\Schemas\TestForm;
use App\Models\Test;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\OrganizationTestService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use UnitEnum;

class TestResource extends BaseResource
{
    protected static ?string $model = Test::class;

    protected static bool $hasOwnership = false;

    protected static bool $superAdminCanCreate = true;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static string|UnitEnum|null $navigationGroup = 'Testiranje';

    protected static ?string $navigationLabel = 'Testovi';

    protected static ?string $modelLabel = 'Test';

    protected static ?string $pluralModelLabel = 'Testovi';

    protected static ?int $navigationSort = 97;

    protected static function getModuleKey(): ?string
    {
        return 'tests';
    }

    public static function form(Schema $schema): Schema
    {
        return TestForm::configure($schema);
    }

    /**
     * ID-evi glavnog korisnika i njegovih podkorisnika koristimo
     * i zbog kompatibilnosti sa starim zapisima koji su možda
     * spremani na Auth::id() prije prelaska na ownerId().
     */
    public static function organizationUserIds(): array
    {
        $user = Auth::user();

        if (! $user) {
            return [];
        }

        $ownerId = $user->ownerId();

        return User::query()
            ->where('id', $ownerId)
            ->orWhere('parent_user_id', $ownerId)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Testovi koje trenutni korisnik smije MIJENJATI.
     *
     * Superadmin:
     * - može upravljati svim testovima
     *
     * Organizacija:
     * - samo vlastitim organizacijskim testovima
     */
    /**
     * Testovi nad kojima korisnik može
     * izvršavati administrativne izmjene.
     *
     * Superadmin:
     * - samo originalni globalni testovi.
     *
     * Organizacijski korisnik:
     * - samo testovi njegove organizacije.
     *
     * Globalni testovi nisu dio ovog upita
     * za organizacijske korisnike jer ih
     * ne smiju izravno mijenjati.
     */
    public static function getManageableQuery(): Builder
    {
        $query = Test::query();

        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
        ) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->isSuperAdmin()) {
            return $query->whereNull('user_id');
        }

        if (
            ! $user->hasModulePermission(
                'tests',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(
            'user_id',
            static::organizationUserIds()
        );
    }
    /**
     * Provjera može li trenutni korisnik upravljati testom.
     */
    /**
     * Provjera vlasništva nad testom.
     *
     * Ova metoda provjerava pripadnost.
     * Konkretna ovlast create/update/delete
     * dodatno se provjerava kroz BaseResource
     * i User::hasModulePermission().
     */
    public static function canManageTest(Test $record): bool
    {
        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
        ) {
            return false;
        }

        /*
        * Superadmin smije upravljati samo
        * originalnim globalnim testovima.
        */
        if ($user->isSuperAdmin()) {
            return $record->user_id === null;
        }

        /*
        * Organizacijski korisnik ne smije
        * izravno mijenjati globalni original.
        */
        if ($record->user_id === null) {
            return false;
        }

        /*
        * Vlasništvo obuhvaća glavnog korisnika
        * i njegove podkorisnike radi kompatibilnosti
        * s postojećim organizacijskim zapisima.
        */
        return in_array(
            (int) $record->user_id,
            static::organizationUserIds(),
            true
        );
    }
    /**
     * Novi test smiju izraditi:
     * - superadmin kao globalni test
     * - glavni korisnik kao organizacijski test
     *
     * Podkorisnik ne može samostalno
     * izrađivati cijele testove.
     */
    public static function canCreate(): bool
    {
        $user = Auth::user();

        return $user !== null
            && $user->canAccessApplication()
            && (
                $user->isSuperAdmin()
                || $user->isOrgAdmin()
            )
            && parent::canCreate();
    }

    /**
     * Provjera smije li korisnik prilagoditi
     * globalni test za svoju organizaciju.
     *
     * Prava se provjeravaju prije kopiranja.
     * Sam servis ponovno provjerava autorizaciju
     * kako bi se zaštitio i izravni zahtjev.
     */
    public static function canCustomizeGlobal(
        Test $record,
        string $module = 'tests'
    ): bool {
        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
            || $user->isSuperAdmin()
        ) {
            return false;
        }

        if (
            ! in_array(
                $module,
                ['tests', 'questions', 'answers'],
                true
            )
            || $record->user_id !== null
            || $record->is_archived
        ) {
            return false;
        }

        if (
            ! $user->hasModulePermission('tests', 'view')
            || ! $user->hasModulePermission(
                $module,
                'update'
            )
        ) {
            return false;
        }

        return app(OrganizationTestService::class)
            ->managementQuery($user)
            ->whereKey($record->getKey())
            ->exists();
    }
    /**
     * Zaštita direktnog /edit URL-a.
     */
    /**
     * Zaštita pregleda pojedinačnog testa.
     *
     * Korisnik mora imati pravo pregleda
     * i test mora biti dio njegova
     * dopuštenog organizacijskog upita.
     */
    public static function canView(Model $record): bool
    {
        return $record instanceof Test
            && parent::canView($record)
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }

    public static function canEdit($record): bool
    {
        return $record instanceof Test
            && parent::canEdit($record)
            && static::canManageTest($record);
    }

    /**
     * Test koji već ima barem jedan riješeni pokušaj
     * dio je povijesti testiranja i ne smije se brisati.
     */
    public static function hasHistoricalUsage(Test $record): bool
    {
        return TestAttempt::query()
            ->where('test_id', $record->id)
            ->exists();
    }

    /**
     * Provjerava ima li korisnik pravo brisanja testa
     * neovisno o povijesnoj upotrebi.
     */
    /**
     * Fizičko brisanje dopuštamo
     * samo superadminu za globalni original
     * koji nema organizacijskih kopija
     * niti organizacijskih zapisa skrivanja.
     *
     * Organizacijski testovi koristit će
     * arhiviranje umjesto fizičkog brisanja.
     */
    public static function canDeleteWithoutHistoryCheck(
        Test $record
    ): bool {
        $user = Auth::user();

        if (
            ! $user
            || ! $user->isSuperAdmin()
            || $record->user_id !== null
        ) {
            return false;
        }

        if (
            $record->organizationCopies()->exists()
            || DB::table('organization_hidden_tests')
                ->where(
                    'test_id',
                    $record->getKey()
                )
                ->exists()
        ) {
            return false;
        }

        return parent::canDelete($record)
            && static::canManageTest($record);
    }

    /**
     * Zaštita brisanja.
     *
     * Test s poviješću pokušaja ne smije se obrisati.
     */
    public static function canDelete($record): bool
    {
        return $record instanceof Test
            && static::canDeleteWithoutHistoryCheck($record)
            && ! static::hasHistoricalUsage($record);
    }
    /**
     * Arhiviranje organizacijskog testa.
     *
     * Samo glavni korisnik organizacije.
     * Ne mijenja globalne originale.
     */
    public static function canArchiveOrganizationTest(
        Test $record
    ): bool {
        $user = Auth::user();

        return $user !== null
            && $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'delete'
            )
            && $record->user_id !== null
            && ! $record->is_archived
            && static::canManageTest($record);
    }

    /**
     * Ponovno aktiviranje arhiviranog testa.
     *
     * Samo glavni korisnik organizacije.
     */
    public static function canRestoreOrganizationTest(
        Test $record
    ): bool {
        $user = Auth::user();

        return $user !== null
            && $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'delete'
            )
            && $record->user_id !== null
            && $record->is_archived
            && static::canManageTest($record);
    }

    /**
     * Provjera je li globalni test skriven
     * za prijavljenu organizaciju.
     */
    public static function isGlobalHiddenForOrganization(
        Test $record
    ): bool {
        $user = Auth::user();

        if (
            ! $user
            || $user->isSuperAdmin()
            || $record->user_id !== null
        ) {
            return false;
        }

        return DB::table('organization_hidden_tests')
            ->where(
                'organization_user_id',
                (int) $user->ownerId()
            )
            ->where('test_id', $record->getKey())
            ->exists();
    }

    /**
     * Skrivanje globalnog testa.
     *
     * Organizacija može samo promijeniti
     * vlastitu dostupnost globalnog testa.
     */
    public static function canHideGlobalTest(
        Test $record
    ): bool {
        $user = Auth::user();

        return $user !== null
            && $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'update'
            )
            && $record->user_id === null
            && ! $record->is_archived
            && ! static::isGlobalHiddenForOrganization(
                $record
            )
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }

    /**
     * Ponovno prikazivanje skrivenog
     * globalnog testa.
     */
    public static function canShowGlobalTest(
        Test $record
    ): bool {
        $user = Auth::user();

        return $user !== null
            && $user->isOrgAdmin()
            && $user->canAccessApplication()
            && $user->hasModulePermission(
                'tests',
                'update'
            )
            && $record->user_id === null
            && static::isGlobalHiddenForOrganization(
                $record
            )
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }
    /**
     * Vidljivost zapisa.
     *
     * Superadmin vidi sve radi administracije.
     *
     * Organizacija vidi:
     * - globalne testove
     * - vlastite testove
     * - stare testove eventualno spremljene na ID podkorisnika
     */
    /**
     * Glavni upit za prikaz testova.
     *
     * Superadmin:
     * vidi samo globalne originale.
     *
     * Organizacijski korisnik:
     * vidi globalne testove i vlastite testove.
     *
     * Ako postoji organizacijska kopija
     * globalnog testa, prikazuje se kopija,
     * a globalni original se ne duplicira.
     *
     * Tenant scope se primjenjuje i na
     * izravne URL-ove i globalnu pretragu.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
        ) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn(
            'tests.id',
            app(OrganizationTestService::class)
                ->managementQuery($user)
                ->select('tests.id')
        );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('naziv')
                    ->label('Naziv')
                    ->searchable()
                    ->sortable(),

                static::userTableColumn(),

                TextColumn::make('izvor_organizacije')
                    ->label('Izvor')
                    ->state(
                        fn (Test $record): string => match (true) {
                            $record->user_id === null => 'Globalni',
                            $record->source_test_id !== null => 'Prilagođeni',
                            default => 'Vlastiti',
                        }
                    )
                    ->badge(),

                TextColumn::make('status_aktivnosti')
                    ->label('Status')
                    ->state(
                        fn (Test $record): string =>
                            $record->is_archived
                                ? 'Arhiviran'
                                : 'Aktivan'
                    )
                    ->badge(),

                TextColumn::make('sifra')
                    ->label('Šifra')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('minimalni_prolaz')
                    ->label('Prolaz (%)')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('Dodano')
                    ->date('d.m.Y.')
                    ->sortable(),
            ])
            ->actions([
                /*
                * PRILAGODI GLOBALNI TEST
                *
                * Prvom izmjenom stvara se organizacijska
                * kopija sa svim pitanjima i odgovorima.
                *
                * Ako kopija već postoji, servis vraća
                * postojeću verziju.
                */
                Action::make('customize')
                    ->label('Prilagodi za organizaciju')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('primary')
                    ->visible(
                        fn (Test $record): bool =>
                            static::canCustomizeGlobal($record)
                    )
                    ->action(function (Test $record, $livewire): void {
                        abort_unless(
                            static::canCustomizeGlobal($record),
                            403
                        );

                        $user = Auth::user();

                        abort_unless($user !== null, 403);

                        $copy = app(
                            OrganizationTestService::class
                        )->copyGlobal(
                            $record,
                            $user,
                            'tests'
                        );

                        $livewire->redirect(
                            static::getUrl('edit', [
                                'record' => $copy->getKey(),
                            ])
                        );
                    }),

                /*
                * ARHIVIRAJ ORGANIZACIJSKI TEST
                *
                * Test ostaje u bazi, a postojeći
                * rezultati ostaju sačuvani.
                *
                * Arhivirani test više nije dostupan
                * za nova rješavanja.
                */
                Action::make('archiveTest')
                    ->label('Arhiviraj test')
                    ->icon('heroicon-o-archive-box')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Arhivirati test?')
                    ->modalDescription(
                        'Test više neće biti dostupan za nova rješavanja. '
                        . 'Postojeći rezultati ostat će sačuvani.'
                    )
                    ->visible(
                        fn (Test $record): bool =>
                            static::canArchiveOrganizationTest(
                                $record
                            )
                    )
                    ->action(function (Test $record): void {
                        abort_unless(
                            static::canArchiveOrganizationTest(
                                $record
                            ),
                            403
                        );

                        $record->update([
                            'is_archived' => true,
                        ]);

                        Notification::make()
                            ->title('Test je arhiviran.')
                            ->success()
                            ->send();
                    }),

                /*
                * VRATI ARHIVIRANI TEST
                *
                * Ponovno ga omogućuje za rješavanje
                * unutar pripadajuće organizacije.
                */
                Action::make('restoreTest')
                    ->label('Vrati test')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Ponovno aktivirati test?')
                    ->visible(
                        fn (Test $record): bool =>
                            static::canRestoreOrganizationTest(
                                $record
                            )
                    )
                    ->action(function (Test $record): void {
                        abort_unless(
                            static::canRestoreOrganizationTest(
                                $record
                            ),
                            403
                        );

                        $record->update([
                            'is_archived' => false,
                        ]);

                        Notification::make()
                            ->title('Test je ponovno aktiviran.')
                            ->success()
                            ->send();
                    }),

                /*
                * SAKRIJ GLOBALNI TEST
                *
                * Skrivanje vrijedi samo za organizaciju
                * prijavljenog glavnog korisnika.
                *
                * Globalni original se ne mijenja.
                */
                Action::make('hideGlobalTest')
                    ->label('Sakrij za organizaciju')
                    ->icon('heroicon-o-eye-slash')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->modalHeading('Sakriti globalni test?')
                    ->modalDescription(
                        'Globalni test neće biti dostupan za nova '
                        . 'rješavanja u vašoj organizaciji. '
                        . 'Druge organizacije neće biti zahvaćene.'
                    )
                    ->visible(
                        fn (Test $record): bool =>
                            static::canHideGlobalTest($record)
                    )
                    ->action(function (Test $record): void {
                        abort_unless(
                            static::canHideGlobalTest($record),
                            403
                        );

                        app(
                            OrganizationTestService::class
                        )->hideGlobal(
                            $record,
                            Auth::user()
                        );

                        Notification::make()
                            ->title(
                                'Globalni test skriven je za organizaciju.'
                            )
                            ->success()
                            ->send();
                    }),

                /*
                * VRATI SKRIVENI GLOBALNI TEST
                *
                * Uklanja samo organizacijsko skrivanje.
                */
                Action::make('showGlobalTest')
                    ->label('Vrati globalni test')
                    ->icon('heroicon-o-eye')
                    ->color('success')
                    ->visible(
                        fn (Test $record): bool =>
                            static::canShowGlobalTest($record)
                    )
                    ->action(function (Test $record): void {
                        abort_unless(
                            static::canShowGlobalTest($record),
                            403
                        );

                        app(
                            OrganizationTestService::class
                        )->unhideGlobal(
                            $record,
                            Auth::user()
                        );

                        Notification::make()
                            ->title(
                                'Globalni test ponovno je dostupan.'
                            )
                            ->success()
                            ->send();
                    }),
                EditAction::make()
                    ->label('Uredi')
                    ->visible(
                        fn (Test $record): bool =>
                            static::canEdit($record)
                    ),

                DeleteAction::make()
                    ->label('Obriši')
                    ->requiresConfirmation()
                    ->visible(
                        fn (Test $record): bool =>
                            static::canDelete($record)
                    ),

                Action::make('deleteBlocked')
                    ->label('Obriši')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->disabled()
                    ->tooltip(
                        'Test nije moguće obrisati jer postoji povijest riješenih testova.'
                    )
                    ->visible(
                        fn (Test $record): bool =>
                            static::canDeleteWithoutHistoryCheck($record)
                            && static::hasHistoricalUsage($record)
                    ),
            ])
            ->bulkActions([]);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()->count();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTests::route('/'),
            'create' => Pages\CreateTest::route('/create'),
            'edit' => Pages\EditTest::route('/{record}/edit'),
        ];
    }
}
