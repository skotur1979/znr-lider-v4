<?php

namespace App\Filament\Resources\OntoRecords\Pages;

use App\Filament\Resources\OntoRecords\OntoRecordResource;
use App\Filament\Resources\WasteTrackingForms\WasteTrackingFormResource;
use App\Models\OntoEntry;
use App\Models\WasteTrackingForm;
use App\Services\OntoService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use RuntimeException;

class ViewOntoRecord extends ViewRecord
{
    protected static string $resource = OntoRecordResource::class;

    protected string $view =
        'filament.resources.onto-records.pages.view-onto-record';

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->label('Uredi')
                ->color('warning')
                ->icon('heroicon-o-pencil-square')
                ->visible(
                    fn (): bool =>
                        ! $this->record->trashed()
                        && OntoRecordResource::canEdit(
                            $this->record
                        )
                ),

            Action::make('reopen_onto')
                ->label('Ponovno otvori')
                ->icon('heroicon-o-lock-open')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        OntoRecordResource::canReopen(
                            $this->record
                        )
                )
                ->requiresConfirmation()
                ->modalHeading(
                    'Ponovno otvoriti ONTO?'
                )
                ->modalDescription(
                    'ONTO će se ponovno otvoriti radi korekcije. Postojeće stavke i prateći listovi ostaju sačuvani. Datum zatvaranja bit će uklonjen.'
                )
                ->modalSubmitActionLabel(
                    'Ponovno otvori'
                )
                ->action(function (): void {
                    abort_unless(
                        OntoRecordResource::canReopen(
                            $this->record
                        ),
                        403
                    );

                    try {
                        app(OntoService::class)
                            ->reopenOntoRecord(
                                $this->record
                            );

                        Notification::make()
                            ->title(
                                'ONTO je ponovno otvoren.'
                            )
                            ->success()
                            ->send();

                        $this->redirect(
                            OntoRecordResource::getUrl(
                                'view',
                                [
                                    'record' => $this->record,
                                ]
                            )
                        );
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('add_input')
                ->label('Unesi ulaz')
                ->icon('heroicon-o-plus-circle')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        ! auth()->user()?->isSuperAdmin()
                        && ! $this->record->is_closed
                        && ! $this->record->trashed()
                )
                ->form([
                    DatePicker::make('entry_date')
                        ->label('Datum')
                        ->required()
                        ->displayFormat('d.m.Y.')
                        ->format('Y-m-d')
                        ->native(false)
                        ->default(now()),

                    TextInput::make('quantity_kg')
                        ->label('Količina (kg)')
                        ->required()
                        ->numeric()
                        ->minValue(0.01),

                    TextInput::make('method')
                        ->label('Način')
                        ->default('UVL')
                        ->maxLength(100)
                        ->helperText(
                            'Primjer: UVL - Ulaz otpada, K - Korekcija stanja'
                        ),

                    Textarea::make('note')
                        ->label('Napomena')
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    if (auth()->user()?->isSuperAdmin()) {
                        abort(403);
                    }

                    try {
                        app(OntoService::class)->addInput(
                            $this->record,
                            $data['entry_date'],
                            (float) $data['quantity_kg'],
                            $data['method'] ?? 'UVL',
                            $data['note'] ?? null,
                        );

                        Notification::make()
                            ->title('Ulaz otpada je uspješno evidentiran.')
                            ->success()
                            ->send();

                        $this->redirect(
                            static::getResource()::getUrl(
                                'view',
                                [
                                    'record' => $this->record,
                                ]
                            )
                        );
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('add_output')
                ->label('Unesi izlaz')
                ->icon('heroicon-o-minus-circle')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        ! auth()->user()?->isSuperAdmin()
                        && ! $this->record->is_closed
                        && ! $this->record->trashed()
                )
                ->form([
                    DatePicker::make('entry_date')
                        ->label('Datum')
                        ->required()
                        ->displayFormat('d.m.Y.')
                        ->format('Y-m-d')
                        ->native(false)
                        ->default(now()),

                    TextInput::make('quantity_kg')
                        ->label('Količina (kg)')
                        ->required()
                        ->numeric()
                        ->minValue(0.01),

                    TextInput::make('method')
                        ->label('Način')
                        ->default('IP')
                        ->maxLength(100)
                        ->helperText(
                            'Primjer: IP-PL-001/2026, IVP, K'
                        ),

                    Textarea::make('note')
                        ->label('Napomena')
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    if (auth()->user()?->isSuperAdmin()) {
                        abort(403);
                    }

                    try {
                        app(OntoService::class)->addOutput(
                            $this->record,
                            $data['entry_date'],
                            (float) $data['quantity_kg'],
                            $data['method'] ?? 'IP',
                            $data['note'] ?? null,
                        );

                        Notification::make()
                            ->title('Izlaz otpada je uspješno evidentiran.')
                            ->success()
                            ->send();

                        $this->redirect(
                            static::getResource()::getUrl(
                                'view',
                                [
                                    'record' => $this->record,
                                ]
                            )
                        );
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title($e->getMessage())
                            ->danger()
                            ->send();
                    }
                }),

            Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon('heroicon-o-document-arrow-down')
                ->color('danger')
                ->action(function () {
                    $record = $this->record->load([
                        'wasteType',
                        'entries',
                        'organization',
                        'organizationLocation',
                    ]);

                    $pdf = Pdf::loadView(
                        'pdf.onto-record',
                        [
                            'record' => $record,
                        ]
                    )->setPaper('a4', 'landscape');

                    return response()->streamDownload(
                        fn () => print($pdf->output()),
                        'onto-obrazac-' . $record->id . '.pdf'
                    );
                }),

            Action::make('create_tracking_form')
                ->label('Novi prateći list')
                ->icon('heroicon-o-document-text')
                ->color('info')
                ->visible(
                    fn (): bool =>
                        ! $this->record->is_closed
                        && ! $this->record->trashed()
                        && ! auth()->user()?->isSuperAdmin()
                        && WasteTrackingFormResource::canCreate()
                )
                ->fillForm(function (): array {
                    $record = $this->record->loadMissing([
                        'organization',
                        'organizationLocation',
                        'wasteType',
                    ]);

                    return [
                        'document_number' =>
                            WasteTrackingFormResource::generateDocumentNumberFromOnto(
                                $record
                            ),

                        'handover_date' => now(),

                        'quantity_kg' => null,

                        'description' =>
                            $record->wasteType?->name ?? '',

                        'note' => null,
                    ];
                })
                ->form([
                    TextInput::make('document_number')
                        ->label('Broj PL-O')
                        ->required()
                        ->maxLength(255)
                        ->helperText(
                            'Broj je automatski predložen, ali ga možete ručno promijeniti.'
                        ),

                    DatePicker::make('handover_date')
                        ->label('Datum predaje')
                        ->native(false)
                        ->displayFormat('d.m.Y.')
                        ->format('Y-m-d')
                        ->required(),

                    TextInput::make('quantity_kg')
                        ->label('Količina (kg)')
                        ->required()
                        ->numeric()
                        ->minValue(0.01),

                    Textarea::make('description')
                        ->label('Opis otpada')
                        ->rows(2)
                        ->required(),

                    Textarea::make('note')
                        ->label('Napomena')
                        ->rows(3),
                ])
                ->action(function (array $data): void {
                    abort_unless(
                        WasteTrackingFormResource::canCreate(),
                        403,
                        'Nemate ovlasti za izradu pratećeg lista.'
                    );
                    /*
                     * Superadmin smije pregledavati postojeće ONTO zapise,
                     * ali ne smije izrađivati nove poslovne dokumente
                     * u ime organizacije.
                     */
                    if (auth()->user()?->isSuperAdmin()) {
                        abort(403);
                    }

                    $record = $this->record->loadMissing([
                        'organization',
                        'organizationLocation',
                        'wasteType',
                    ]);

                    $rawWasteCode = (string) (
                        $record->wasteType?->waste_code ?? ''
                    );

                    $wasteCodeDigits = preg_replace(
                        '/\D/',
                        '',
                        str_replace('*', '', $rawWasteCode)
                    );

                    $displayWasteCode = '';

                    if ($wasteCodeDigits !== '') {
                        $displayWasteCode = trim(
                            chunk_split(
                                $wasteCodeDigits,
                                2,
                                ' '
                            )
                        );

                        if (str_contains($rawWasteCode, '*')) {
                            $displayWasteCode .= '*';
                        }
                    }

                    $description = filled(
                        $data['description'] ?? null
                    )
                        ? trim((string) $data['description'])
                        : (string) (
                            $record->wasteType?->name ?? ''
                        );

                    $trackingForm = WasteTrackingForm::create([
                        /*
                         * Prateći list uvijek nasljeđuje vlasnika
                         * ONTO obrasca.
                         */
                        'user_id' => $record->user_id,

                        'onto_record_id' => $record->id,

                        'document_number' => filled(
                            $data['document_number'] ?? null
                        )
                            ? trim(
                                (string) $data['document_number']
                            )
                            : WasteTrackingFormResource::
                                generateDocumentNumberFromOnto(
                                    $record
                                ),

                        'handover_date' =>
                            $data['handover_date'] ?? now(),

                        'quantity_kg' =>
                            $data['quantity_kg'],

                        'waste_code_manual' =>
                            $displayWasteCode,

                        'waste_description' =>
                            $description,

                        'description' =>
                            $description,

                        'waste_kind' =>
                            str_contains(
                                $rawWasteCode,
                                '*'
                            )
                                ? 'opasni'
                                : 'neopasni',

                        'sender_name' =>
                            $record->organization?->company_name
                            ?? $record->organization?->name,

                        'sender_person_name' =>
                            $record->organization?->company_name
                            ?? $record->organization?->name,

                        'sender_oib' =>
                            $record->organization?->oib,

                        'sender_nkd_code' =>
                            $record->organization?->nkd_code,

                        'sender_contact_person' =>
                            $record->organization?->contact_person,

                        'sender_contact_data' =>
                            $record->organization?->contact_data,

                        'sender_address' =>
                            $record
                                ->organizationLocation
                                ?->address
                            ?? $record
                                ->organization
                                ?->address,

                        'dispatch_point' =>
                            $record
                                ->organizationLocation
                                ?->address
                            ?? $record
                                ->organization
                                ?->address,

                        'note' =>
                            $data['note'] ?? null,

                        'status' => 'draft',
                    ]);

                    Notification::make()
                        ->title('Prateći list je kreiran.')
                        ->body(
                            'Broj PL-O, ključni broj i opis otpada automatski su popunjeni.'
                        )
                        ->success()
                        ->send();

                    $this->redirect(
                        WasteTrackingFormResource::getUrl(
                            'edit',
                            [
                                'record' => $trackingForm,
                            ]
                        )
                    );
                }),
        ];
    }


    /**
     * Dohvaća samo stavku kojoj korisnik smije pristupiti.
     * ID stavke dolazi iz preglednika pa se uvijek
     * ponovno provjeravaju organizacija i ovlasti.
     */
    protected function getEditableOntoEntry(int $entryId): OntoEntry
    {
        $ontoRecord = OntoRecordResource::getEloquentQuery()
            ->whereKey($this->getRecord()->getKey())
            ->firstOrFail();

        abort_unless(
            ! $ontoRecord->is_closed
            && ! $ontoRecord->trashed()
            && OntoRecordResource::canEdit($ontoRecord),
            403
        );

        $entry = OntoEntry::query()
            ->where('onto_record_id', $ontoRecord->getKey())
            ->whereKey($entryId)
            ->firstOrFail();

        abort_if($entry->waste_tracking_form_id !== null, 403);

        return $entry;
    }

    /**
     * Uređivanje pojedine ručno evidentirane
     * ONTO stavke kroz Filament modal.
     */
    public function editEntryAction(): Action
    {
        return Action::make('editEntry')
            ->label('Uredi')
            ->icon('heroicon-o-pencil-square')
            ->color('warning')
            ->size(\Filament\Support\Enums\Size::Small)
            ->modalHeading('Ispravi ONTO stavku')
            ->modalSubmitActionLabel('Spremi ispravak')
            ->visible(
                fn (): bool =>
                    ! $this->getRecord()->is_closed
                    && ! $this->getRecord()->trashed()
                    && OntoRecordResource::canEdit($this->getRecord())
            )
            ->fillForm(function (array $arguments): array {
                $entry = $this->getEditableOntoEntry(
                    (int) ($arguments['entry'] ?? 0)
                );

                return [
                    'entry_date' => $entry->entry_date?->format('Y-m-d'),

                    'quantity_kg' => $entry->entry_type === 'input'
                        ? (float) $entry->input_kg
                        : (float) $entry->output_kg,

                    'method' => $entry->method,

                    'note' => $entry->note,
                ];
            })
            ->form([
                DatePicker::make('entry_date')
                    ->label('Datum')
                    ->required()
                    ->displayFormat('d.m.Y.')
                    ->format('Y-m-d')
                    ->native(false),

                TextInput::make('quantity_kg')
                    ->label('Količina (kg)')
                    ->required()
                    ->numeric()
                    ->minValue(0.01),

                TextInput::make('method')
                    ->label('Način')
                    ->maxLength(100),

                Textarea::make('note')
                    ->label('Napomena')
                    ->rows(3),
            ])
            ->action(function (array $data, array $arguments): void {
                $entry = $this->getEditableOntoEntry(
                    (int) ($arguments['entry'] ?? 0)
                );

                try {
                    app(OntoService::class)->updateEntry(
                        $this->getRecord(),
                        (int) $entry->getKey(),
                        $data['entry_date'],
                        (float) $data['quantity_kg'],
                        $data['method'] ?? null,
                        $data['note'] ?? null,
                    );

                    Notification::make()
                        ->title('ONTO stavka uspješno je ispravljena.')
                        ->success()
                        ->send();

                    $this->redirect(
                        static::getResource()::getUrl(
                            'view',
                            ['record' => $this->getRecord()]
                        )
                    );
                } catch (RuntimeException $e) {
                    Notification::make()
                        ->title($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    protected function getViewData(): array
    {
        $record = $this->getRecord()->load([
            'organization',
            'organizationLocation',
            'wasteType',
            'entries',
        ]);

        return [
            'record' => $record,
            'entries' => $record->entries,
        ];
    }
}