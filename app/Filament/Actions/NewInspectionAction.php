<?php

namespace App\Filament\Actions;

use App\Filament\Resources\Machines\MachineResource;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Models\Machine;
use App\Models\Miscellaneous;
use App\Models\User;
use App\Services\InspectionHistoryService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use App\Filament\Forms\Components\InspectionFileUpload;
use App\Support\InspectionAttachmentLimits;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class NewInspectionAction
{
    public static function make(
        Machine|Miscellaneous $record,
        ?string $pregled = null
    ): Action {
        $isMachine =
            $record instanceof Machine;

        $resource = $isMachine
            ? MachineResource::class
            : MiscellaneousResource::class;

        return Action::make('newInspection')
            ->record($record)

            ->label('Novo ispitivanje')

            ->icon('heroicon-o-plus-circle')

            ->color('primary')

            /*
             * Postojeća prava modula, ownership
             * i status matičnog zapisa.
             */
            ->visible(
                fn (): bool =>
                    self::canRenew($record)
            )

            ->authorize(
                fn (): bool =>
                    self::canRenew($record)
            )

            /*
             * InspectionHistoryService upravlja
             * vlastitom DB transakcijom i čišćenjem
             * datoteka u slučaju pogreške.
             */
            ->databaseTransaction(false)

            ->modalHeading('Novo ispitivanje')

            ->modalDescription(
                'Prethodno ispitivanje i pripadajući prilozi '
                . 'bit će spremljeni u povijest ispitivanja. '
                . 'Postojeći matični zapis ostaje nepromijenjen '
                . 'u pogledu identiteta, QR koda i lokacija.'
            )

            ->modalSubmitActionLabel(
                'Spremi novo ispitivanje'
            )

            ->modalCancelActionLabel(
                'Odustani'
            )

            /*
             * Podatke dohvaćamo prilikom
             * otvaranja obrasca.
             */
            ->fillForm(
                function () use (
                    $record,
                    $isMachine
                ): array {
                    $current = $record->fresh();

                    abort_unless(
                        $current !== null,
                        404
                    );

                    abort_unless(
                        self::canRenew($current),
                        403
                    );

                    $examinerField = $isMachine
                        ? 'examined_by'
                        : 'examiner';

                    return [
                        /*
                         * Verzija zapisa za zaštitu
                         * od istovremenih izmjena.
                         */
                        'expected_version' =>
                            app(
                                InspectionHistoryService::class
                            )->versionFor($current),

                        /*
                         * Datume novog ispitivanja
                         * korisnik unosi ručno.
                         */
                        'examination_valid_from' =>
                            null,

                        'examination_valid_until' =>
                            null,

                        /*
                         * Ispitivač se može ponovno
                         * koristiti ili promijeniti.
                         */
                        'examiner' =>
                            $current->{$examinerField},

                        /*
                         * Broj izvještaja i napomena
                         * odnose se na novo ispitivanje.
                         */
                        'report_number' =>
                            null,

                        'remark' =>
                            null,

                        /*
                         * Stari prilozi ne prenose se
                         * u novo ispitivanje.
                         */
                        'pdf' => [],
                    ];
                }
            )

            ->schema([
                Hidden::make('expected_version')
                    ->required()
                    ->rules([
                        'string',
                        'size:64',
                    ]),

                Grid::make(2)
                    ->schema([
                        DatePicker::make(
                            'examination_valid_from'
                        )
                            ->label('Vrijedi od')
                            ->required()
                            ->format('Y-m-d')
                            ->displayFormat('d.m.Y.')
                            ->weekStartsOnMonday()
                            ->timezone('Europe/Zagreb')
                            ->native(false),

                        DatePicker::make(
                            'examination_valid_until'
                        )
                            ->label('Vrijedi do')
                            ->required()
                            ->format('Y-m-d')
                            ->displayFormat('d.m.Y.')
                            ->weekStartsOnMonday()
                            ->timezone('Europe/Zagreb')
                            ->native(false)
                            ->afterOrEqual(
                                'examination_valid_from'
                            )
                            ->validationMessages([
                                'after_or_equal' =>
                                    'Datum do kada ispitivanje vrijedi '
                                    . 'ne može biti prije početnog datuma.',
                            ]),

                        TextInput::make('examiner')
                            ->label('Ispitao')
                            ->maxLength(
                                $isMachine ? 191 : 256
                            )
                            ->required(false),

                        TextInput::make('report_number')
                            ->label('Broj izvještaja')
                            ->maxLength(191)
                            ->required(false),
                    ]),

                Textarea::make('remark')
                    ->label('Napomena')
                    ->rows(3)
                    ->maxLength(1024)
                    ->required(false)
                    ->columnSpanFull(),

                /*
                 * Prilozi nisu obavezni.
                 *
                 * Filament ne sprema trajno datoteke.
                 * Privremene upload objekte obrađuje
                 * InspectionHistoryService.
                 */
                InspectionFileUpload::make('pdf')
                    ->label('Prilozi (neobavezno)')
                    ->disk('local')
                    ->multiple()
                    ->required(false)
                    ->maxFiles(
                        InspectionAttachmentLimits::MAX_FILES
                    )
                    ->maxSize(
                        InspectionAttachmentLimits::MAX_FILE_KB
                    )
                    ->storeFiles(false)
                    ->preventFilePathTampering()
                    ->acceptedFileTypes([
                        'application/pdf',
                        'application/msword',
                        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                        'application/vnd.ms-excel',
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'image/jpeg',
                        'image/png',
                        'image/gif',
                        'image/webp',
                        'application/zip',
                        'application/x-rar-compressed',
                    ])
                    ->helperText(
                        'Najviše 10 priloga ukupne veličine do 50 MB. '
                        . 'Prilozi nisu obavezni.'
                    )
                    ->columnSpanFull(),
            ])

            /*
             * Spremanje novog ispitivanja.
             */
            ->action(
                function (
                    array $data,
                    Action $action
                ) use (
                    $record,
                    $resource,
                    $pregled
                ) {
                    /*
                     * Dodatna provjera prije
                     * pozivanja zajedničkog servisa.
                     */
                    abort_unless(
                        self::canRenew($record),
                        403
                    );

                    $expectedVersion =
                        $data['expected_version'] ?? '';

                    unset(
                        $data['expected_version']
                    );

                    try {
                        app(
                            InspectionHistoryService::class
                        )->renew(
                            $record,
                            $data,
                            $expectedVersion
                        );
                    } catch (
                        ValidationException $exception
                    ) {
                        Notification::make()
                            ->title(
                                'Novo ispitivanje nije spremljeno'
                            )
                            ->body(
                                $exception
                                    ->validator
                                    ->errors()
                                    ->first()
                            )
                            ->danger()
                            ->send();

                        /*
                         * Obrazac ostaje otvoren.
                         */
                        $action->halt();

                    } catch (
                        HttpExceptionInterface
                        | ModelNotFoundException $exception
                    ) {
                        /*
                         * Sigurnosne greške ne pretvaramo
                         * u obične obavijesti.
                         */
                        throw $exception;

                    } catch (Throwable $exception) {
                        report($exception);

                        Notification::make()
                            ->title(
                                'Novo ispitivanje nije spremljeno'
                            )
                            ->body(
                                'Dogodila se pogreška tijekom '
                                . 'spremanja ispitivanja. '
                                . 'Pokušajte ponovno ili '
                                . 'kontaktirajte administratora.'
                            )
                            ->danger()
                            ->send();

                        $action->halt();
                    }

                    Notification::make()
                        ->title(
                            'Novo ispitivanje je spremljeno'
                        )
                        ->body(
                            'Prethodno ispitivanje spremljeno je '
                            . 'u povijest ispitivanja.'
                        )
                        ->success()
                        ->send();

                    /*
                     * Ponovno otvaramo isti matični zapis.
                     *
                     * Zadržavamo postojeći kontekst
                     * pregleda isteklih i skorih rokova.
                     */
                    $parameters = [
                        'record' => $record->getKey(),
                    ];

                    if (
                        in_array(
                            $pregled,
                            ['isteklo', 'uskoro'],
                            true
                        )
                    ) {
                        $parameters['pregled'] =
                            $pregled;
                    }

                    return redirect(
                        $resource::getUrl(
                            'view',
                            $parameters
                        )
                    );
                }
            );
    }

    /*
     * Provjera dostupnosti akcije.
     */
    private static function canRenew(
        Machine|Miscellaneous $record
    ): bool {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        /*
         * Novo ispitivanje nije moguće
         * na deaktiviranom zapisu.
         */
        if ($record->trashed()) {
            return false;
        }

        $ownerId = (int) $record->user_id;

        if ($ownerId <= 0) {
            return false;
        }

        /*
         * Tenant izolacija.
         */
        if (
            ! $user->isSuperAdmin()
            && $ownerId !== (int) $user->ownerId()
        ) {
            return false;
        }

        $resource = $record instanceof Machine
            ? MachineResource::class
            : MiscellaneousResource::class;

        /*
         * Potrebno je pravo pregleda
         * i uređivanja odgovarajućeg modula.
         */
        return
            $resource::allowsModulePermission('view')
            && $resource::allowsModulePermission('update');
    }
}