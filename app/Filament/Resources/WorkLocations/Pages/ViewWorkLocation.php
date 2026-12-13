<?php

namespace App\Filament\Resources\WorkLocations\Pages;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use App\Services\StorageQuotaService;
use App\Services\WorkLocationAttachmentService;
use App\Services\WorkLocationLifecycleService;
use App\Exports\WorkLocationReportExport;
use App\Services\ActivityLogger;
use App\Services\WorkLocationReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Validation\ValidationException;

class ViewWorkLocation extends ViewRecord
{
    protected static string $resource =
        WorkLocationResource::class;

    public function getTitle(): string
    {
        return 'Pregled lokacija ili Gradilišta';
    }

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()
                ->label('Uredi lokaciju'),

            $this->locationManagementActions(),

            $this->reportActions(),

            Action::make('addAttachments')
                ->label('Dodaj priloge')
                ->icon('heroicon-o-paper-clip')
                ->color('gray')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canEdit(
                            $this->getRecord()
                        )
                )
                ->modalHeading('Dodavanje priloga lokacije')
                ->modalSubmitActionLabel('Spremi priloge')
                ->schema([

                    FileUpload::make('new_attachments')
                        ->label('Dokumenti i fotografije')
                        ->disk('local')
                        ->visibility('private')
                        ->multiple()
                        ->required()
                        ->maxFiles(
                            WorkLocationAttachmentService::MAX_FILES
                        )
                        ->maxSize(
                            WorkLocationAttachmentService::MAX_FILE_SIZE
                        )
                        ->acceptedFileTypes(
                            WorkLocationAttachmentService::ALLOWED_MIME_TYPES
                        )
                        ->preventFilePathTampering()
                        ->storeFiles(false)
                        ->previewable(false)
                        ->helperText(
                            fn (): string =>
                                'Najviše 5 priloga ukupno, do 30 MB po datoteci. '
                                . 'Iskorištenost prostora: '
                                . app(StorageQuotaService::class)
                                    ->usageText(
                                        (int) $this->getRecord()->user_id
                                    )
                        )
                        ->columnSpanFull(),

                ])
                ->action(
                    function (
                        array $data,
                        Action $action
                    ): void {

                        try {

                            app(
                                WorkLocationAttachmentService::class
                            )->add(
                                $this->getRecord(),
                                $data['new_attachments'] ?? []
                            );

                        } catch (ValidationException $exception) {

                            Notification::make()
                                ->title('Prilozi nisu spremljeni')
                                ->body(
                                    collect($exception->errors())
                                        ->flatten()
                                        ->first()
                                )
                                ->danger()
                                ->send();

                            $action->halt();

                            return;
                        }

                        $this->getRecord()->refresh();

                        Notification::make()
                            ->title('Prilozi su uspješno spremljeni')
                            ->success()
                            ->send();
                    }
                ),

        Action::make('removeAttachment')
            ->label('Ukloni prilog')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->visible(
                fn (): bool =>
                    WorkLocationResource::canEdit(
                        $this->getRecord()
                    )
                    && count(
                        $this->getRecord()->attachments ?? []
                    ) > 0
            )
            ->modalHeading('Uklanjanje priloga')
            ->modalDescription(
                'Odaberite prilog koji želite ukloniti. '
                . 'Uklanjanje nije moguće poništiti.'
            )
            ->modalSubmitActionLabel('Ukloni prilog')
            ->schema([

                Select::make('attachment')
                    ->label('Prilog za uklanjanje')
                    ->options(
                        function (): array {

                            $record = $this->getRecord();

                            $options = [];

                            foreach (
                                $record->attachments ?? []
                                as $file
                            ) {

                                if (
                                    ! is_string($file)
                                    || ! $record->hasAttachment($file)
                                ) {
                                    continue;
                                }

                                $options[$file] = preg_replace(
                                    '/^[A-Z0-9]{26}_/',
                                    '',
                                    basename($file)
                                ) ?? basename($file);
                            }

                            return $options;
                        }
                    )
                    ->required()
                    ->native(false)
                    ->searchable()
                    ->columnSpanFull(),

            ])
            ->action(
                function (array $data): void {

                    app(
                        WorkLocationAttachmentService::class
                    )->remove(
                        $this->getRecord(),
                        $data['attachment']
                    );

                    $this->getRecord()->refresh();

                    Notification::make()
                        ->title('Prilog je uklonjen iz evidencije')
                        ->success()
                        ->send();
                }
            ),

        ];
    }

        /*
    |--------------------------------------------------------------------------
    | Upravljanje statusom lokacije
    |--------------------------------------------------------------------------
    */

    private function locationManagementActions(): ActionGroup
    {
        return ActionGroup::make([

            /*
             * Završetak radilišta ili gradilišta.
             */

            Action::make('completeWorkLocation')
                ->label('Završi radilište')
                ->icon('heroicon-o-check-circle')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canEdit(
                            $this->getRecord()
                        )
                        && $this->getRecord()->isTemporary()
                        && $this->getRecord()->status
                            !== WorkLocation::STATUS_COMPLETED
                )
                ->requiresConfirmation()
                ->modalHeading('Završetak radilišta')
                ->modalDescription(
                    'Sve aktivne dodjele na ovom radilištu '
                    . 'bit će zaključene. Povijest dodjela '
                    . 'i svi matični zapisi ostaju sačuvani.'
                )
                ->modalSubmitActionLabel('Završi radilište')
                ->schema([

                    DatePicker::make('actual_end_date')
                        ->label('Stvarni datum završetka')
                        ->default(today()->toDateString())
                        ->displayFormat('d.m.Y.')
                        ->native(false)
                        ->maxDate(today())
                        ->minDate(
                            fn () =>
                                $this->getRecord()->start_date
                        )
                        ->required(),

                ])
                ->action(
                    function (
                        array $data,
                        Action $action
                    ): void {

                        $this->executeLifecycleAction(
                            $action,
                            fn () =>
                                app(
                                    WorkLocationLifecycleService::class
                                )->complete(
                                    $this->getRecord(),
                                    $data['actual_end_date']
                                ),
                            'Radilište je uspješno završeno'
                        );
                    }
                ),

            /*
             * Deaktiviranje aktivne lokacije.
             */

            Action::make('deactivateWorkLocation')
                ->label('Deaktiviraj lokaciju')
                ->icon('heroicon-o-pause-circle')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canEdit(
                            $this->getRecord()
                        )
                        && $this->getRecord()->status
                            === WorkLocation::STATUS_ACTIVE
                )
                ->requiresConfirmation()
                ->modalHeading('Deaktiviranje lokacije')
                ->modalDescription(
                    'Sve aktivne dodjele bit će zaključene. '
                    . 'Lokaciju je kasnije moguće ponovno '
                    . 'aktivirati. Matični zapisi ostaju '
                    . 'nepromijenjeni.'
                )
                ->modalSubmitActionLabel('Deaktiviraj')
                ->action(
                    function (Action $action): void {

                        $this->executeLifecycleAction(
                            $action,
                            fn () =>
                                app(
                                    WorkLocationLifecycleService::class
                                )->deactivate(
                                    $this->getRecord()
                                ),
                            'Lokacija je deaktivirana'
                        );
                    }
                ),

            /*
             * Ponovno aktiviranje neaktivne lokacije.
             */

            Action::make('reactivateWorkLocation')
                ->label('Aktiviraj lokaciju')
                ->icon('heroicon-o-play-circle')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canEdit(
                            $this->getRecord()
                        )
                        && $this->getRecord()->status
                            === WorkLocation::STATUS_INACTIVE
                )
                ->requiresConfirmation()
                ->modalHeading('Aktiviranje lokacije')
                ->modalDescription(
                    'Lokacija će ponovno biti dostupna '
                    . 'za dodjeljivanje resursa. Prethodno '
                    . 'zaključene dodjele neće se automatski '
                    . 'ponovno aktivirati.'
                )
                ->modalSubmitActionLabel('Aktiviraj')
                ->action(
                    function (Action $action): void {

                        $this->executeLifecycleAction(
                            $action,
                            fn () =>
                                app(
                                    WorkLocationLifecycleService::class
                                )->reactivate(
                                    $this->getRecord()
                                ),
                            'Lokacija je ponovno aktivirana'
                        );
                    }
                ),

            /*
             * Arhiviranje lokacije.
             */

            Action::make('archiveWorkLocation')
                ->label('Arhiviraj lokaciju')
                ->icon('heroicon-o-archive-box')
                ->color('gray')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canEdit(
                            $this->getRecord()
                        )
                        && ! $this->getRecord()->isArchived()
                )
                ->requiresConfirmation()
                ->modalHeading('Arhiviranje lokacije')
                ->modalDescription(
                    'Sve preostale aktivne dodjele bit će '
                    . 'zaključene. Podaci lokacije, prilozi '
                    . 'i kompletna povijest ostaju sačuvani. '
                    . 'Arhivirana lokacija više neće biti '
                    . 'dostupna za uređivanje i nove dodjele.'
                )
                ->modalSubmitActionLabel('Arhiviraj')
                ->action(
                    function (Action $action): void {

                        $this->executeLifecycleAction(
                            $action,
                            fn () =>
                                app(
                                    WorkLocationLifecycleService::class
                                )->archive(
                                    $this->getRecord()
                                ),
                            'Lokacija je uspješno arhivirana'
                        );
                    }
                ),

        ])
            ->label('Upravljanje lokacijom')
            ->icon('heroicon-o-cog-6-tooth')
            ->color('gray')
            ->button()
            ->visible(
                fn (): bool =>
                    WorkLocationResource::canEdit(
                        $this->getRecord()
                    )
            );
    }

    /*
    |--------------------------------------------------------------------------
    | Izvršavanje akcija upravljanja i osvježavanje pregleda
    |--------------------------------------------------------------------------
    */

    private function executeLifecycleAction(
        Action $action,
        \Closure $callback,
        string $successMessage
    ): void {
        try {

            $result = $callback();

        } catch (ValidationException $exception) {

            Notification::make()
                ->title('Radnja nije izvršena')
                ->body(
                    collect($exception->errors())
                        ->flatten()
                        ->first()
                )
                ->danger()
                ->send();

            $action->halt();

            return;
        }

        $this->getRecord()->refresh();

        $notification = Notification::make()
            ->title($successMessage)
            ->success();

        if (is_int($result)) {

            $notification->body(
                'Broj zaključenih dodjela: ' . $result
            );
        }

        $notification->send();

        $this->redirect(
            WorkLocationResource::getUrl(
                'view',
                [
                    'record' => $this->getRecord(),
                ]
            )
        );
    }

        /*
    |--------------------------------------------------------------------------
    | PDF i Excel izvjestaji lokacije
    |--------------------------------------------------------------------------
    */

    private function reportActions(): ActionGroup
    {
        return ActionGroup::make([

            Action::make('exportLocationPdf')
                ->label('PDF izvještaj')
                ->icon('heroicon-o-document-text')
                ->color('danger')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canView(
                            $this->getRecord()
                        )
                )
                ->modalHeading(
                    'PDF izvještaj lokacije'
                )
                ->modalDescription(
                    'Izvještaj sadrži osnovne podatke, pregled rokova i aktivne dodijeljene resurse.'
                )
                ->modalSubmitActionLabel(
                    'Preuzmi PDF'
                )
                ->schema([

                    Checkbox::make('include_history')
                        ->label(
                            'Uključi povijest zaključenih dodjela'
                        )
                        ->default(false),
                ])
                ->action(function (array $data) {

                    $location = $this->getRecord();

                    abort_unless(
                        $location instanceof WorkLocation
                        && WorkLocationResource::canView($location),
                        403
                    );

                    $report = app(
                        WorkLocationReportService::class
                    )->build(
                        $location,
                        (bool) (
                            $data['include_history'] ?? false
                        )
                    );

                    $pdf = Pdf::loadView(
                        'pdf.work-location-report',
                        $report
                    )
                        ->setPaper(
                            'a4',
                            'landscape'
                        )
                        ->setOptions([

                            'defaultFont' =>
                                'DejaVu Sans',

                            'isHtml5ParserEnabled' =>
                                true,

                            'isRemoteEnabled' =>
                                false,

                            'isPhpEnabled' =>
                                false,

                            'isJavascriptEnabled' =>
                                false,
                        ]);

                    $fileName =
                        'Izvjestaj_lokacije_'
                        . $location->getKey()
                        . '_'
                        . now()->format('Y-m-d')
                        . '.pdf';

                    $contents = $pdf->output();

                    ActivityLogger::export(
                        module: 'Lokacije i radilišta',
                        type: 'PDF',
                        description:
                            'Izvještaj lokacije: '
                            . $location->name
                    );

                    return response()->streamDownload(

                        static function () use (
                            $contents
                        ): void {

                            echo $contents;
                        },

                        $fileName,

                        [

                            'Content-Type' =>
                                'application/pdf',

                            'Cache-Control' =>
                                'private, no-store, max-age=0',
                        ]
                    );
                }),

            Action::make('exportLocationExcel')
                ->label('Excel izvještaj')
                ->icon('heroicon-o-table-cells')
                ->color('success')
                ->visible(
                    fn (): bool =>
                        WorkLocationResource::canView(
                            $this->getRecord()
                        )
                )
                ->modalHeading(
                    'Excel izvještaj lokacije'
                )
                ->modalDescription(
                    'Excel dokument sadrži pregled lokacije, rokova i zasebne radne listove povezanih modula.'
                )
                ->modalSubmitActionLabel(
                    'Preuzmi Excel'
                )
                ->schema([

                    Checkbox::make('include_history')
                        ->label(
                            'Uključi povijest zaključenih dodjela'
                        )
                        ->default(false),
                ])
                ->action(function (array $data) {

                    $location = $this->getRecord();

                    abort_unless(
                        $location instanceof WorkLocation
                        && WorkLocationResource::canView($location),
                        403
                    );

                    $report = app(
                        WorkLocationReportService::class
                    )->build(
                        $location,
                        (bool) (
                            $data['include_history'] ?? false
                        )
                    );

                    $fileName =
                        'Izvjestaj_lokacije_'
                        . $location->getKey()
                        . '_'
                        . now()->format('Y-m-d')
                        . '.xlsx';

                    $response = app(
                        WorkLocationReportExport::class
                    )->download(
                        $report,
                        $fileName
                    );

                    ActivityLogger::export(
                        module: 'Lokacije i radilišta',
                        type: 'Excel',
                        description:
                            'Izvještaj lokacije: '
                            . $location->name
                    );

                    return $response;
                }),

        ])
            ->label('Izvještaji')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->button();
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }
}
