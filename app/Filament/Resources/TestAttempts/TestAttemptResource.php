<?php

namespace App\Filament\Resources\TestAttempts;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\TestAttempts\Pages;
use App\Models\Test;
use App\Models\TestAttempt;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class TestAttemptResource extends BaseResource
{
    protected static ?string $model = TestAttempt::class;

    /*
     * Riješeni test pripada organizaciji.
     *
     * user_id = ownerId()
     *
     * Glavni korisnik i svi podkorisnici iste organizacije
     * zato vide iste rezultate testiranja.
     */
    protected static bool $hasOwnership = true;

    protected static \BackedEnum|string|null $navigationIcon =
        'heroicon-o-document-text';

    protected static \UnitEnum|string|null $navigationGroup =
        'Testiranje';

    protected static ?string $navigationLabel =
        'Riješeni testovi';

    protected static ?string $modelLabel =
        'Riješeni test';

    protected static ?string $pluralModelLabel =
        'Riješeni testovi';

    protected static ?int $navigationSort = 96;

    protected static function getModuleKey(): ?string
    {
        return 'test_attempts';
    }

    /*
     * Pokušaji testa ne kreiraju se ručno iz administracije.
     * Nastaju kroz korisničko rješavanje testa.
     */
    public static function canCreate(): bool
    {
        return false;
    }

    /*
     * Povijesni rezultat testa ne smije se
     * naknadno ručno uređivati.
     */
    public static function canEdit(Model $record): bool
    {
        return false;
    }

    /*
     * Povijesni pokušaji testiranja predstavljaju
     * evidenciju provedenog testiranja.
     *
     * Ne dopuštamo hard-delete kroz administracijski UI
     * ni superadminu ni organizacijskim korisnicima.
     *
     * Eventualna buduća pravila retencije, anonimizacije
     * ili arhiviranja trebaju biti zaseban kontrolirani proces.
     */
    /*
     * Brisanje rijesenog testa dopusteno je iskljucivo
     * glavnom korisniku organizacije.
     *
     * - Superadmin ne moze brisati rezultate.
     * - Podkorisnik ne moze brisati rezultate.
     * - Org admin smije brisati samo vlastite rezultate.
     * - Korisnik mora imati pristup zapisu.
     */
    public static function canDelete(Model $record): bool
    {
        $user = Auth::user();

        if (
            ! $record instanceof TestAttempt
            || ! $user
            || ! $user->isOrgAdmin()
            || ! $user->canAccessApplication()
        ) {
            return false;
        }

        if (
            (int) $record->user_id !==
            (int) $user->ownerId()
        ) {
            return false;
        }

        /*
         * Provjera da je zapis dostupan trenutnoj
         * organizaciji kroz postojeci tenant scope
         * i autorizaciju resursa.
         */
        return static::canView($record);
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    /*
     * BaseResource radi tenant izolaciju:
     *
     * superadmin -> svi zapisi
     * organizacija -> user_id = ownerId()
     *
     * Ovdje dodatno učitavamo samo relacije
     * potrebne za prikaz tablice.
     */
    /**
     * Riješeni testovi prema ovlastima korisnika.
     *
     * SUPERADMIN:
     * - vidi rezultate globalnih originalnih testova
     * - ne vidi rezultate organizacijskih kopija
     * - ne vidi rezultate vlastitih organizacijskih testova
     *
     * ORGANIZACIJA:
     * - vidi isključivo rezultate svoje organizacije
     * - postojeći BaseResource zadržava ownerId scope
     *
     * Povijesni zapisi ostaju nepromijenjeni.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with([
                'user',
                'test',
            ]);

        $user = Auth::user();

        /*
        * Provjera aktivnog računa i ovlasti.
        */
        if (
            ! $user
            || ! $user->canAccessApplication()
            || ! $user->hasModulePermission(
                'test_attempts',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        /*
        * Superadmin:
        * samo rezultati globalnih testova.
        *
        * Organizacijski testovi imaju
        * user_id različit od NULL.
        */
        if ($user->isSuperAdmin()) {
            return $query->whereHas(
                'test',
                fn (Builder $testQuery): Builder =>
                    $testQuery->whereNull('user_id')
            );
        }

        /*
        * Glavni korisnik i podkorisnici:
        * BaseResource već ograničava rezultate
        * na ownerId prijavljene organizacije.
        */
        return $query;
    }

    /**
     * Pregled pojedinačnog riješenog testa.
     *
     * Osim postojeće autorizacije provjeravamo
     * je li zapis dio dopuštenog upita.
     *
     * Tako organizacijski rezultati nisu
     * dostupni drugoj organizaciji ili
     * superadminu kroz administracijski resurs.
     */
    public static function canView(Model $record): bool
    {
        return $record instanceof TestAttempt
            && parent::canView($record)
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->paginated([
                10,
                25,
                50,
                'all',
            ])
            ->defaultSort(
                'created_at',
                'desc'
            )
            ->columns([
                static::userTableColumn(),
                TextColumn::make('test.naziv')
                    ->label('Naziv testa')
                    /*
                    * Prednost dajemo povijesnom nazivu
                    * iz test_snapshot.
                    *
                    * Ako je riječ o starijem zapisu bez
                    * snimke, koristimo postojeći naziv testa.
                    *
                    * Tako promjena naziva organizacijskog
                    * testa ne mijenja prikaz stare evidencije.
                    */
                    ->formatStateUsing(
                        fn ($state, TestAttempt $record): string =>
                            (string) (
                                data_get(
                                    $record->test_snapshot,
                                    'test.naziv'
                                ) ?: $state ?: '—'
                            )
                    )

                    ->searchable()
                    ->sortable()
                    ->limit(30)
                    ->wrap()
                    ->extraAttributes([
                        'style' => 'max-width:220px;',
                    ]),

                TextColumn::make('ime_prezime')
                    ->label('Ime i prezime')
                    ->searchable()
                    ->limit(22)
                    ->wrap()
                    ->extraAttributes([
                        'style' => 'max-width:145px;',
                    ]),

                TextColumn::make('oib')
                    ->label('OIB')
                    ->searchable()
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make('radno_mjesto')
                    ->label('Radno mjesto')
                    ->searchable()
                    ->limit(18)
                    ->wrap()
                    ->toggleable()
                    ->extraAttributes([
                        'style' => 'max-width:120px;',
                    ]),

                TextColumn::make('datum_rodjenja')
                    ->label('Rođen')
                    ->date('d.m.Y.')
                    ->alignCenter()
                    ->toggleable(),

                TextColumn::make('bodovi_osvojeni')
                    ->label('Bod.')
                    ->sortable()
                    ->alignCenter(),

                TextColumn::make('rezultat')
                    ->label('Rez. %')
                    ->formatStateUsing(
                        fn ($state): string =>
                            number_format(
                                (float) $state,
                                2,
                                ',',
                                '.'
                            ) . '%'
                    )
                    ->sortable()
                    ->alignCenter(),

                IconColumn::make('prolaz')
                    ->label('Prolaz')
                    ->boolean()
                    ->alignCenter(),

                TextColumn::make('created_at')
                    ->label('Slanje')
                    ->date('d.m.Y.')
                    ->sortable()
                    ->alignCenter(),
            ])
            ->filters([
                /*
                 * Prikazujemo samo testove za koje postoje
                 * pokušaji koje trenutni korisnik smije vidjeti.
                 *
                 * Tako organizaciji u filteru ne izlažemo
                 * nazive testova drugih organizacija.
                 */
                SelectFilter::make('test_id')
                    ->label('Vrsta testa')
                    ->options(function (): array {
                        $testIds = static::getEloquentQuery()
                            ->reorder()
                            ->select('test_attempts.test_id')
                            ->whereNotNull('test_attempts.test_id')
                            ->distinct()
                            ->pluck('test_attempts.test_id');

                        return Test::query()
                            ->whereIn('id', $testIds)
                            ->orderBy('naziv')
                            ->pluck('naziv', 'id')
                            ->toArray();
                    })
                    ->searchable()
                    ->preload(),
            ])
            ->actions([
                Action::make('show')
                    ->label('Prikaži')
                    ->icon('heroicon-o-eye')
                    ->url(
                        fn (TestAttempt $record): string =>
                            route(
                                'test-attempts.show',
                                $record
                            )
                    )
                    ->openUrlInNewTab(),

                Action::make('pdf')
                    ->label('PDF')
                    ->icon('heroicon-o-document-text')
                    ->url(
                        fn (TestAttempt $record): string =>
                            route(
                                'test-attempts.download',
                                $record
                            )
                    )
                    ->openUrlInNewTab(),
                /*
                 * Pojedinacno brisanje rijesenog testa.
                 *
                 * Akcija je vidljiva samo org adminu
                 * i dodatno autorizirana na serveru.
                 */
                DeleteAction::make()
                    ->label('Obriši')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(
                        fn (TestAttempt $record): bool =>
                            static::canDelete($record)
                    )
                    ->authorize(
                        fn (TestAttempt $record): bool =>
                            static::canDelete($record)
                    )
                    ->requiresConfirmation()
                    ->modalHeading(
                        'Trajno brisanje riješenog testa'
                    )
                    ->modalDescription(
                        'Jeste li sigurni da želite trajno '
                        . 'obrisati ovaj riješeni test? '
                        . 'Rezultat i pripadajući odabrani '
                        . 'odgovori bit će uklonjeni. '
                        . 'Ovu radnju nije moguće poništiti.'
                    )
                    ->successNotificationTitle(
                        'Riješeni test je obrisan.'
                    ),
            ])
            ->bulkActions([]);
    }

    public static function getNavigationBadge(): ?string
    {
        return (string) static::getEloquentQuery()
            ->reorder()
            ->count();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTestAttempts::route('/'),
        ];
    }
}