<?php

namespace App\Filament\Resources\Questions\Schemas;

use App\Filament\Resources\Questions\QuestionResource;
use App\Filament\Resources\Tests\TestResource;
use App\Models\Answer;
use App\Models\Question;
use App\Models\Test;
use Illuminate\Support\Facades\Auth;
use Filament\Forms;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class QuestionForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->schema([
            Section::make('Pitanje')
                ->columns(2)
                ->schema([
                    Select::make('test_id')
                        ->label('Test')
                        ->options(
                            fn (): array =>
                                TestResource::getManageableQuery()
                                    ->orderBy('naziv')
                                    ->pluck('naziv', 'id')
                                    ->toArray()
                        )
                        ->searchable()
                        ->preload()
                        ->native(false)
                        ->required()
                        ->placeholder('Odaberite test')

                        /*
                        * Kod stvaranja pitanja:
                        * korisnik bira dopušteni test.
                        *
                        * Kod uređivanja:
                        * prikazuje se postojeći test,
                        * ali ga nije moguće promijeniti.
                        *
                        * Dodatna serverska zaštita nalazi
                        * se u EditQuestion.php.
                        */
                        ->disabledOn('edit')

                        ->columnSpanFull(),

                    TextInput::make('tekst')
                        ->label('Tekst pitanja')
                        ->required()
                        ->columnSpanFull(),

                        Toggle::make('is_active')
                        ->label('Aktivno pitanje')
                        ->helperText(
                            'Isključeno pitanje ne koristi se u budućim rješavanjima.'
                        )
                        ->default(true)
                        ->columnSpanFull(),

                    FileUpload::make('slika_path')
                        ->label('Slika uz pitanje')
                        ->image()
                        ->disk('public')
                        ->directory('questions')
                        ->visibility('public')
                        ->maxSize(2048)
                        ->columnSpanFull(),

                    Toggle::make('visestruki_odgovori')
                        ->label('Dozvoli više točnih odgovora')
                        ->helperText(
                            'Omogući ako pitanje ima više ispravnih odgovora.'
                        )
                        ->columnSpanFull(),
                ]),

            Section::make('Odgovori')
                ->schema([
                    Repeater::make('answers')
                        ->label('Odgovori')

                        /*
                        * Repeater mora poštovati ovlasti
                        * za modul Odgovori.
                        *
                        * Kreiranje pitanja:
                        * potrebna je ovlast answers:create.
                        *
                        * Uređivanje pitanja:
                        * potrebna je ovlast answers:update.
                        *
                        * Ako korisnik nema potrebnu ovlast,
                        * odgovori se prikazuju bez mogućnosti izmjene.
                        */
                        ->disabled(
                            fn (string $operation): bool =>
                                Auth::user()?->hasModulePermission(
                                    'answers',
                                    $operation === 'create'
                                        ? 'create'
                                        : 'update'
                                ) !== true
                        )

                        ->relationship()
                        ->schema([
                            TextInput::make('tekst')
                                ->label('Tekst odgovora')
                                ->required(),

                            FileUpload::make('slika_path')
                                ->label('Slika uz odgovor')
                                ->image()
                                ->disk('public')
                                ->directory('answers')
                                ->visibility('public')
                                ->maxSize(2048),

                            Forms\Components\Toggle::make('is_correct')
                                ->label('Točan odgovor'),

                                Toggle::make('is_active')
                                    ->label('Aktivan odgovor')
                                    ->helperText(
                                        'Isključeni odgovor neće se prikazivati u budućim rješavanjima.'
                                    )
                                    ->default(true),
                        ])
                        ->columns(2)
                        ->createItemButtonLabel('Dodaj odgovor')
                        /*
                        * Dodavanje novih odgovora dopušteno je
                        * samo uz ovlast answers:create.
                        */
                        ->addable(
                            fn (): bool =>
                                Auth::user()?->hasModulePermission(
                                    'answers',
                                    'create'
                                ) === true
                        )

                        /*
                        * Pri stvaranju novog pitanja dopuštamo
                        * uklanjanje još nespremljenih redaka.
                        *
                        * Pri uređivanju postojećeg pitanja
                        * brisanje odgovora zahtijeva
                        * zasebnu ovlast answers:delete.
                        *
                        * Serversku zaštitu fizičkog brisanja
                        * dodat ćemo i u Answer model.
                        */
                        ->deletable(
                            fn (string $operation): bool =>
                                Auth::user()?->hasModulePermission(
                                    'answers',
                                    $operation === 'create'
                                        ? 'create'
                                        : 'delete'
                                ) === true
                        )
                        /*
                         * Kada se odgovor kreira kroz Repeater,
                         * CreateAnswer stranica se NE izvršava.
                         *
                         * Zato ownership odgovora postavljamo
                         * prema testu kojem pripada pitanje.
                         */
                        ->mutateRelationshipDataBeforeCreateUsing(
                            function (
                                array $data,
                                ?Question $record,
                                string $operation
                            ): array {
                                $user = Auth::user();

                                $record?->loadMissing('test');

                                /*
                                * Provjera:
                                * - autentificirani korisnik
                                * - pravo dodavanja odgovora
                                * - pitanje pripada dopuštenom testu
                                * - pravo stvaranja ili uređivanja pitanja
                                */
                                abort_unless(
                                    $user !== null
                                    && $user->hasModulePermission(
                                        'answers',
                                        'create'
                                    )
                                    && $record?->test !== null
                                    && TestResource::canManageTest(
                                        $record->test
                                    )
                                    && (
                                        $operation === 'create'
                                            ? QuestionResource::canCreate()
                                            : QuestionResource::canEdit(
                                                $record
                                            )
                                    ),
                                    403
                                );

                                /*
                                * Odgovor mora pripadati istom
                                * vlasniku kao pripadajući test.
                                */
                                $data['user_id'] =
                                    $record->test->user_id;

                                /*
                                * Novi odgovor nije kopija
                                * globalnog odgovora.
                                */
                                $data['source_answer_id'] = null;

                                $data['is_active'] =
                                    (bool) ($data['is_active'] ?? true);

                                return $data;
                            }
                        )
                        /*
                         * Isto pravilo vrijedi i kod uređivanja
                         * postojećeg odgovora kroz Repeater.
                         */
                    ->mutateRelationshipDataBeforeSaveUsing(
                        function (
                            array $data,
                            ?Answer $record
                        ): ?array {
                            $user = Auth::user();

                            /*
                            * Ako korisnik nema ovlast uređivanja
                            * odgovora, ne spremamo promjene
                            * postojećih odgovora.
                            *
                            * Pitanje se i dalje može spremiti
                            * ako korisnik ima questions:update.
                            */
                            if (
                                $user?->hasModulePermission(
                                    'answers',
                                    'update'
                                ) !== true
                            ) {
                                return null;
                            }

                            $record?->loadMissing('question.test');

                            /*
                            * Provjera prava uređivanja
                            * pitanja kojem odgovor pripada.
                            */
                            abort_unless(
                                $record?->question !== null
                                && QuestionResource::canEdit(
                                    $record->question
                                ),
                                403
                            );

                            /*
                            * Ne dopuštamo promjenu vlasnika,
                            * pripadnosti pitanju ni veze
                            * s globalnim odgovorom.
                            */
                            $data['user_id'] =
                                $record->user_id;

                            $data['question_id'] =
                                $record->question_id;

                            $data['source_answer_id'] =
                                $record->source_answer_id;

                            return $data;
                        }
                    )
                ]),
        ]);
    }
}