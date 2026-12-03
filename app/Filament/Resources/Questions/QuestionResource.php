<?php

namespace App\Filament\Resources\Questions;

use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Questions\Pages;
use App\Filament\Resources\Questions\Schemas\QuestionForm;
use App\Filament\Resources\Tests\TestResource;
use App\Models\AttemptAnswer;
use App\Models\Question;
use App\Services\OrganizationTestService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use UnitEnum;

class QuestionResource extends BaseResource
{
    protected static ?string $model = Question::class;

    protected static bool $hasOwnership = false;

    protected static bool $superAdminCanCreate = true;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-question-mark-circle';

    protected static string|UnitEnum|null $navigationGroup = 'Testiranje';

    protected static ?string $navigationLabel = 'Pitanja';

    protected static ?string $modelLabel = 'Pitanje';

    protected static ?string $pluralModelLabel = 'Pitanja';

    protected static ?int $navigationSort = 98;

    protected static function getModuleKey(): ?string
    {
        return 'questions';
    }

    public static function form(Schema $schema): Schema
    {
        return QuestionForm::configure($schema);
    }

    /**
     * Pitanja koja trenutni korisnik smije mijenjati.
     *
     * Koristimo TestResource::getManageableQuery() tako da
     * ownership pravilo postoji na jednom mjestu.
     */
    public static function getManageableQuery(): Builder
    {
        return Question::query()
            ->with('test')
            ->whereIn(
                'test_id',
                TestResource::getManageableQuery()->select('id')
            );
    }

    public static function canManageQuestion(Question $record): bool
    {
        $record->loadMissing('test');

        if (! $record->test) {
            return false;
        }

        return TestResource::canManageTest($record->test);
    }
    /**
     * Pregled samo pitanja iz testova dostupnih
     * prijavljenom korisniku.
     *
     * Ova provjera vrijedi i za izravni URL.
     */
    public static function canView(Model $record): bool
    {
        return $record instanceof Question
            && parent::canView($record)
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }

    public static function canEdit($record): bool
    {
        return $record instanceof Question
            && parent::canEdit($record)
            && static::canManageQuestion($record);
    }

    /**
     * Pitanje koje je povezano s povijesnim odgovorom
     * ne smije se brisati.
     */
    public static function hasHistoricalUsage(Question $record): bool
    {
        return AttemptAnswer::query()
            ->where('question_id', $record->id)
            ->exists();
    }

    /**
     * Provjerava ima li korisnik pravo brisanja pitanja
     * neovisno o povijesnoj upotrebi.
     */
    public static function canDeleteWithoutHistoryCheck(Question $record): bool
    {
        return parent::canDelete($record)
            && static::canManageQuestion($record);
    }

    /**
     * Fizičko brisanje pitanja.
     *
     * Pitanje se može obrisati samo ako:
     * - korisnik ima pravo brisanja
     * - pitanje pripada dopuštenom testu
     * - nije korišteno u povijesti testiranja
     * - nema organizacijskih kopija.
     *
     * Ako je bilo koji od tih uvjeta prekršen,
     * pitanje ostaje sačuvano.
     *
     * Za isključivanje iz budućih testova
     * koristi se polje is_active.
     */
    public static function canDelete($record): bool
    {
        return $record instanceof Question
            && static::canDeleteWithoutHistoryCheck($record)
            && ! static::hasHistoricalUsage($record)
            && ! $record->organizationCopies()->exists();
    }

    /**
     * Superadmin vidi sva pitanja.
     *
     * Organizacija vidi pitanja:
     * - globalnih testova
     * - vlastitih organizacijskih testova
     */
    /**
     * Superadmin vidi pitanja globalnih originala.
     *
     * Organizacija vidi:
     * - pitanja vlastitih testova
     * - pitanja globalnih testova koje nije prilagodila
     * - pitanja svojih organizacijskih kopija
     *
     * Ako je globalni test prilagođen,
     * originalna pitanja više se ne prikazuju
     * toj organizaciji kao zasebni zapisi.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with('test')
            ->withCount('answers')
            ->orderBy('test_id')
            ->orderBy('id');

        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
            || ! $user->hasModulePermission(
                'questions',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        /*
        * Dohvaćamo isključivo pitanja
        * iz testova koji su dostupni
        * trenutnom korisniku.
        *
        * TestResource već rješava:
        * - globalne originale
        * - organizacijske kopije
        * - tenant izolaciju
        */
        return $query->whereIn(
            'test_id',
            TestResource::getEloquentQuery()
                ->select('tests.id')
        );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('question_number')
                    ->label('Br. pitanja')
                    ->alignCenter()
                    ->badge()
                    ->color('warning')
                    ->state(function (Question $record): int {
                        return Question::query()
                            ->where('test_id', $record->test_id)
                            ->where('id', '<=', $record->id)
                            ->count();
                    })
                    ->sortable(false)
                    ->toggleable(),

                TextColumn::make('test.naziv')
                    ->label('Test')
                    ->sortable()
                    ->searchable()
                    ->toggleable(),

                static::userTableColumn(),

                TextColumn::make('tekst')
                    ->label('Pitanje')
                    ->limit(80)
                    ->searchable()
                    ->toggleable(),

                TextColumn::make('answers_count')
                    ->label('Broj odgovora')
                    ->counts('answers')
                    ->sortable()
                    ->alignCenter()
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->label('Aktivno')
                    ->boolean()
                    ->alignCenter()
                    ->toggleable(),

                IconColumn::make('visestruki_odgovori')
                    ->label('Više odgovora')
                    ->boolean()
                    ->alignCenter()
                    ->toggleable(),
            ])
            ->filters([
                SelectFilter::make('test_id')
                    ->label('Test')
                    ->relationship(
                        'test',
                        'naziv',
                        function (Builder $query): void {
                            /*
                            * Filter mora prikazivati samo testove
                            * koji su korisniku stvarno dostupni.
                            *
                            * Ako organizacija ima prilagođenu kopiju,
                            * globalni original neće se nuditi
                            * kao zasebna opcija.
                            */
                            $query->whereIn(
                                'tests.id',
                                TestResource::getEloquentQuery()
                                    ->select('tests.id')
                            );
                        }
                    )
                    ->searchable()
                    ->preload(),
            ])
            ->defaultSort('test_id')
            ->actions([
                /*
                * PRILAGODI GLOBALNO PITANJE
                *
                * Kada organizacija želi urediti globalno pitanje,
                * automatski se kopira cijeli pripadajući test
                * sa svim pitanjima i odgovorima.
                *
                * Globalni original ostaje nepromijenjen.
                */
                Action::make('customizeGlobalQuestion')
                    ->label('Prilagodi i uredi')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('primary')

                    /*
                    * Akcija je dostupna samo korisniku
                    * koji ima ovlast uređivanja pitanja.
                    */
                    ->visible(
                        fn (Question $record): bool =>
                            $record->test !== null
                            && TestResource::canCustomizeGlobal(
                                $record->test,
                                'questions'
                            )
                    )

                    ->action(function (
                        Question $record,
                        $livewire
                    ): void {
                        $user = Auth::user();

                        $record->loadMissing('test');

                        /*
                        * Serverska autorizacija.
                        *
                        * Ne oslanjamo se samo
                        * na vidljivost gumba.
                        */
                        abort_unless(
                            $user !== null
                            && static::canView($record)
                            && $record->test !== null
                            && TestResource::canCustomizeGlobal(
                                $record->test,
                                'questions'
                            ),
                            403
                        );

                        /*
                        * Ako organizacijska kopija ne postoji,
                        * servis je automatski izrađuje.
                        *
                        * Ako već postoji, vraća postojeći test.
                        */
                        $copy = app(
                            OrganizationTestService::class
                        )->copyGlobal(
                            $record->test,
                            $user,
                            'questions'
                        );

                        /*
                        * Pronalazimo organizacijsku kopiju
                        * upravo ovog globalnog pitanja.
                        */
                        $target = Question::query()
                            ->where(
                                'test_id',
                                $copy->getKey()
                            )
                            ->where(
                                'source_question_id',
                                $record->getKey()
                            )
                            ->firstOrFail();

                        /*
                        * Prije otvaranja obrasca
                        * ponovno provjeravamo pravo uređivanja.
                        */
                        abort_unless(
                            static::canEdit($target),
                            403
                        );

                        /*
                        * Otvaramo organizacijsku kopiju pitanja,
                        * nikada globalni original.
                        */
                        $livewire->redirect(
                            static::getUrl('edit', [
                                'record' => $target->getKey(),
                            ])
                        );
                    }),
                EditAction::make()
                    ->label('Uredi')
                    ->visible(
                        fn (Question $record): bool =>
                            static::canEdit($record)
                    ),

                DeleteAction::make()
                    ->label('Obriši')
                    ->requiresConfirmation()
                    ->visible(
                        fn (Question $record): bool =>
                            static::canDelete($record)
                    ),

                Action::make('deleteBlocked')
                    ->label('Obriši')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->disabled()
                    ->tooltip(
                        'Pitanje nije moguće obrisati jer postoji '
                        . 'u povijesti riješenih testova ili ima '
                        . 'organizacijske kopije. '
                        . 'Umjesto brisanja isključite opciju '
                        . 'Aktivno pitanje.'
                    )
                    ->visible(
                        fn (Question $record): bool =>
                            static::canDeleteWithoutHistoryCheck($record)
                            && (
                                static::hasHistoricalUsage($record)
                                || $record->organizationCopies()->exists()
                            )
                    ),
            ])
            ->bulkActions([])
            ->paginated([5, 10, 25, 50, 'all'])
            ->defaultPaginationPageOption(10);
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
            'index' => Pages\ListQuestions::route('/'),
            'create' => Pages\CreateQuestion::route('/create'),
            'edit' => Pages\EditQuestion::route('/{record}/edit'),
        ];
    }
}
