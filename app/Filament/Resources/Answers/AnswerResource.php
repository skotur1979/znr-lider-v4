<?php

namespace App\Filament\Resources\Answers;

use App\Filament\Resources\Answers\Pages;
use App\Filament\Resources\Answers\Schemas\AnswerForm;
use App\Filament\Resources\BaseResource;
use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Tests\TestResource;
use App\Models\Answer;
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

class AnswerResource extends BaseResource
{
    protected static ?string $model = Answer::class;

    protected static bool $hasOwnership = false;

    protected static bool $superAdminCanCreate = true;

    protected static BackedEnum|string|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static string|UnitEnum|null $navigationGroup = 'Testiranje';

    protected static ?string $navigationLabel = 'Odgovori';

    protected static ?string $modelLabel = 'Odgovor';

    protected static ?string $pluralModelLabel = 'Odgovori';

    protected static ?int $navigationSort = 99;

    protected static function getModuleKey(): ?string
    {
        return 'answers';
    }

    public static function form(Schema $schema): Schema
    {
        return AnswerForm::configure($schema);
    }

    /**
     * Odgovori koje korisnik smije uređivati.
     */
    public static function getManageableQuery(): Builder
    {
        return Answer::query()
            ->with(['question.test'])
            ->whereIn(
                'question_id',
                QuestionResource::getManageableQuery()->select('id')
            );
    }

    public static function canManageAnswer(Answer $record): bool
    {
        $record->loadMissing('question.test');

        if (! $record->question) {
            return false;
        }

        return QuestionResource::canManageQuestion(
            $record->question
        );
    }
    /**
     * Pregled pojedinačnog odgovora.
     *
     * Pristup je dopušten samo ako:
     * - korisnik ima pravo pregleda odgovora
     * - odgovor pripada testu koji smije vidjeti
     *
     * Ista provjera štiti izravni URL.
     */
    public static function canView(Model $record): bool
    {
        return $record instanceof Answer
            && parent::canView($record)
            && static::getEloquentQuery()
                ->whereKey($record->getKey())
                ->exists();
    }

    public static function canEdit($record): bool
    {
        return $record instanceof Answer
            && parent::canEdit($record)
            && static::canManageAnswer($record);
    }

    /**
     * Odgovor koji je korišten u povijesnom pokušaju
     * ne smije se brisati.
     */
    public static function hasHistoricalUsage(Answer $record): bool
    {
        return AttemptAnswer::query()
            ->where('answer_id', $record->id)
            ->exists();
    }

    /**
     * Provjerava ima li korisnik pravo brisanja odgovora
     * neovisno o povijesnoj upotrebi.
     */
    public static function canDeleteWithoutHistoryCheck(Answer $record): bool
    {
        return parent::canDelete($record)
            && static::canManageAnswer($record);
    }

    /**
     * Odgovor korišten u povijesti riješenih testova
     * ne smije se obrisati.
     */
    /**
     * Odgovor se može fizički brisati samo ako:
     *
     * - korisnik ima odgovarajuću ovlast
     * - odgovor pripada dopuštenoj organizaciji
     * - nije korišten u povijesti riješenih testova
     * - nema organizacijskih kopija
     *
     * Ako je odgovor povezan s poviješću
     * ili kopijama, koristi se is_active.
     */
    public static function canDelete($record): bool
    {
        return $record instanceof Answer
            && static::canDeleteWithoutHistoryCheck($record)
            && ! static::hasHistoricalUsage($record)
            && ! $record->organizationCopies()->exists();
    }

    /**
     * Superadmin vidi sve.
     *
     * Organizacija vidi odgovore:
     * - globalnih testova
     * - testova svoje organizacije
     */
    /**
     * Dohvat odgovora prema organizacijskim pravilima.
     *
     * Superadmin:
     * - vidi samo odgovore globalnih originala.
     *
     * Glavni korisnik i podkorisnici:
     * - vide odgovore vlastitih testova
     * - vide odgovore dopuštenih globalnih testova
     * - nakon prilagodbe vide organizacijske kopije
     *
     * Globalni original čija organizacijska kopija
     * postoji više se ne prikazuje toj organizaciji.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['question.test']);

        $user = Auth::user();

        if (
            ! $user
            || ! $user->canAccessApplication()
            || ! $user->hasModulePermission(
                'answers',
                'view'
            )
        ) {
            return $query->whereRaw('1 = 0');
        }

        /*
        * Answer pripada pitanju, a pitanje testu.
        *
        * Koristimo postojeći tenant-scope
        * iz TestResource kako bismo izbjegli
        * zasebna i različita pravila pristupa.
        */
        return $query->whereHas(
            'question',
            function (Builder $questionQuery): void {
                $questionQuery->whereIn(
                    'test_id',
                    TestResource::getEloquentQuery()
                        ->select('tests.id')
                );
            }
        );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->paginated([10, 25, 50, 100, 200, 'all'])
            ->columns([
                TextColumn::make('question.test.naziv')
                    ->label('Test')
                    ->limit(35)
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('question_number')
                    ->label('Br. pitanja')
                    ->alignCenter()
                    ->badge()
                    ->color('warning')
                    ->state(function (Answer $record): string {
                        if (! $record->question) {
                            return '—';
                        }

                        $number = Question::query()
                            ->where(
                                'test_id',
                                $record->question->test_id
                            )
                            ->where(
                                'id',
                                '<=',
                                $record->question_id
                            )
                            ->count();

                        return (string) $number;
                    })
                    ->toggleable(),

                TextColumn::make('question.tekst')
                    ->label('Pitanje')
                    ->limit(60)
                    ->searchable()
                    ->sortable()
                    ->toggleable(),

                static::userTableColumn(),

                TextColumn::make('tekst')
                    ->label('Odgovor')
                    ->searchable()
                    ->limit(120)
                    ->tooltip(
                        fn (Answer $record): ?string =>
                            $record->tekst
                    )
                    ->extraAttributes([
                        'style' => '
                            min-width: 420px;
                            max-width: 520px;
                            white-space: normal;
                            line-height: 1.3;
                        ',
                    ])
                    ->toggleable(),

                IconColumn::make('is_active')
                    ->label('Aktivno')
                    ->boolean()
                    ->alignCenter()
                    ->toggleable(),

                IconColumn::make('is_correct')
                    ->label('Točno?')
                    ->boolean()
                    ->alignCenter()
                    ->toggleable(),
            ])
            ->defaultSort('question_id')
            ->filters([
                SelectFilter::make('test_id')
                    ->label('Test')
                    ->relationship(
                        'question.test',
                        'naziv',
                        function (Builder $query): void {
                            /*
                            * U filteru prikazujemo isključivo testove
                            * koje prijavljeni korisnik smije vidjeti.
                            *
                            * Time sprječavamo prikaz:
                            * - tuđih organizacijskih testova
                            * - globalnog originala ako postoji kopija
                            * - organizacijskih kopija superadminu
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
            ->actions([
                /*
                * PRILAGODI GLOBALNI ODGOVOR
                *
                * Prvom izmjenom globalnog odgovora
                * automatski se stvara organizacijska kopija
                * cijelog testa, svih pitanja i odgovora.
                *
                * Zatim se otvara upravo kopija
                * odabranog odgovora.
                *
                * Globalni original ostaje nepromijenjen.
                */
                Action::make('customizeGlobalAnswer')
                    ->label('Prilagodi i uredi')
                    ->icon('heroicon-o-document-duplicate')
                    ->color('primary')

                    ->visible(function (Answer $record): bool {
                        $record->loadMissing('question.test');

                        return $record->question?->test !== null
                            && static::canView($record)
                            && TestResource::canCustomizeGlobal(
                                $record->question->test,
                                'answers'
                            );
                    })

                    ->action(function (
                        Answer $record,
                        $livewire
                    ): void {
                        $user = Auth::user();

                        $record->loadMissing('question.test');

                        /*
                        * Provjera pristupa:
                        * - autentificirani korisnik
                        * - pravo pregleda odgovora
                        * - pravo prilagodbe globalnog testa
                        *   kroz modul Odgovori
                        */
                        abort_unless(
                            $user !== null
                            && $record->question?->test !== null
                            && static::canView($record)
                            && TestResource::canCustomizeGlobal(
                                $record->question->test,
                                'answers'
                            ),
                            403
                        );

                        /*
                        * Organizacijska kopija nastaje samo
                        * ako za organizaciju još ne postoji.
                        *
                        * Servis ponovno provjerava ovlasti.
                        */
                        $copy = app(
                            OrganizationTestService::class
                        )->copyGlobal(
                            $record->question->test,
                            $user,
                            'answers'
                        );

                        /*
                        * Pronalazimo organizacijsku verziju
                        * upravo ovog odgovora.
                        *
                        * Provjeravamo i pripadnost pitanju
                        * unutar kopiranog testa.
                        */
                        $target = Answer::query()
                            ->where(
                                'source_answer_id',
                                $record->getKey()
                            )
                            ->whereHas(
                                'question',
                                fn (Builder $query): Builder =>
                                    $query->where(
                                        'test_id',
                                        $copy->getKey()
                                    )
                            )
                            ->firstOrFail();

                        /*
                        * Završna provjera prije otvaranja
                        * stranice za uređivanje.
                        */
                        abort_unless(
                            static::canEdit($target),
                            403
                        );

                        /*
                        * Uređujemo organizacijsku kopiju,
                        * nikada superadminov original.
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
                        fn (Answer $record): bool =>
                            static::canEdit($record)
                    ),

                DeleteAction::make()
                    ->label('Obriši')
                    ->requiresConfirmation()
                    ->visible(
                        fn (Answer $record): bool =>
                            static::canDelete($record)
                    ),

                Action::make('deleteBlocked')
                    ->label('Obriši')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->disabled()
                    ->tooltip(
                        'Odgovor nije moguće obrisati jer postoji '
                        . 'u povijesti riješenih testova ili ima '
                        . 'organizacijske kopije. '
                        . 'Umjesto brisanja možete ga deaktivirati.'
                    )
                    ->visible(
                        fn (Answer $record): bool =>
                            static::canDeleteWithoutHistoryCheck($record)
                            && (
                                static::hasHistoricalUsage($record)
                                || $record->organizationCopies()->exists()
                            )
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
            'index' => Pages\ListAnswers::route('/'),
            'create' => Pages\CreateAnswer::route('/create'),
            'edit' => Pages\EditAnswer::route('/{record}/edit'),
        ];
    }
}
