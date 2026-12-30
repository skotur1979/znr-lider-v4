<?php

namespace App\Filament\Resources\PPELogs\Pages;

use App\Exports\PpeItemsAllExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\Pages\BaseListRecords;
use App\Filament\Resources\PPELogs\PPELogResource;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ListPPELogs extends BaseListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        PPELogResource::class;

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    #[Locked]
    public ?string $excelImportToken = null;

    /**
     * Kod filtriranja rokova treba prikazati i naziv pripadajuće OZO.
     * Koristi se primijenjeni filter, uključujući postojeći odabir s dashboarda.
     */
    protected function getFilterRequiredColumns(): array
    {
        $pregled = data_get(
            $this->getTableFilterState('pregled'),
            'value'
        );

        return in_array($pregled, ['isteklo', 'istek'], true)
            ? ['nazivi', 'istek']
            : [];
    }

    public function mount(): void
    {
        parent::mount();

        /*
        |--------------------------------------------------------------------------
        | DASHBOARD -> FILAMENT FILTER
        |--------------------------------------------------------------------------
        |
        | Dashboard koristi:
        |
        | ?pregled=isteklo
        | ?pregled=uskoro
        |
        | Filament filter koristi:
        |
        | isteklo
        | istek
        |
        */

        $pregled =
            request()->query(
                'pregled'
            );

        if ($pregled === 'isteklo') {
            $this->tableFilters[
                'pregled'
            ][
                'value'
            ] = 'isteklo';
        }

        if ($pregled === 'uskoro') {
            $this->tableFilters[
                'pregled'
            ][
                'value'
            ] = 'istek';
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Novi OZO')
                ->icon(
                    'heroicon-o-plus'
                )
                ->color(
                    'warning'
                ),

            /*
            |--------------------------------------------------------------------------
            | IZVOZ U EXCEL
            |--------------------------------------------------------------------------
            |
            | Izvoz sada poštuje:
            |
            | - trenutno odabrani Filament filter
            | - pretragu tablice
            | - tenant / organization scope
            |
            | Osim filtriranja PPELog zapisa, vrijednost filtera
            | prosljeđujemo i PpeItemsAllExport klasi kako bi
            | filtrirala i pojedinačne OZO stavke.
            |
            */

            Action::make(
                'export_excel'
            )
                ->label(
                    'Izvoz u Excel'
                )
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color(
                    'success'
                )
                ->visible(
                    fn (): bool =>
                        PPELogResource::allowsModulePermission(
                            'view'
                        )
                )
                ->action(
                    function () {
                        abort_unless(
                            PPELogResource::allowsModulePermission(
                                'view'
                            ),
                            403
                        );

                        /*
                         * Trenutno odabrani Filament filter.
                         */
                        $pregled =
                            $this->tableFilters[
                                'pregled'
                            ][
                                'value'
                            ]
                            ?? request()->query(
                                'pregled'
                            )
                            ?? 'svi';

                        /*
                         * Dashboard koristi "uskoro",
                         * Filament filter koristi "istek".
                         */
                        $pregled =
                            match ($pregled) {
                                'uskoro' =>
                                    'istek',

                                'isteklo',
                                'istek',
                                'deaktivirani' =>
                                    $pregled,

                                default =>
                                    'svi',
                            };

                        /*
                         * Uzimamo samo zapise koji su prošli
                         * trenutni Filament filter, pretragu
                         * i korisnički scope.
                         */
                        $logIds =
                            $this
                                ->getFilteredSortedTableQuery()
                                ->pluck(
                                    'id'
                                )
                                ->map(
                                    fn ($id): int =>
                                        (int) $id
                                )
                                ->values()
                                ->all();

                        /*
                         * Naziv datoteke prema filteru.
                         */
                        $prefix =
                            match ($pregled) {
                                'isteklo' =>
                                    'OZO-ISTEKLO',

                                'istek' =>
                                    'OZO-USKORO',

                                'deaktivirani' =>
                                    'OZO-DEAKTIVIRANI',

                                default =>
                                    'OZO-SVI',
                            };

                        return Excel::download(
                            new PpeItemsAllExport(
                                $logIds,
                                $pregled
                            ),
                            $prefix
                            . '-'
                            . now()->format(
                                'd-m-Y'
                            )
                            . '.xlsx'
                        );
                    }
                ),

            /*
            |--------------------------------------------------------------------------
            | UVOZ ZADUŽENJA IZ EXCELA
            |--------------------------------------------------------------------------
            */

            Action::make(
                'import_excel'
            )
                ->label(
                    'Uvoz iz Excela'
                )
                ->icon(
                    'heroicon-o-document-arrow-up'
                )
                ->color(
                    'warning'
                )
                ->visible(
                    fn (): bool =>
                        auth()->user() !== null
                        && ! auth()->user()->isSuperAdmin()
                        && PPELogResource::canCreate()
                        && PPELogResource::allowsModulePermission(
                            'update'
                        )
                        && auth()->user()->hasModulePermission(
                            'ppe_logs',
                            'create'
                        )
                        && auth()->user()->hasModulePermission(
                            'ppe_logs',
                            'update'
                        )
                )
                ->modalHeading(
                    'Uvoz zaduženja OZO iz Excela'
                )
                ->modalDescription(
                    'Svaki red predstavlja jedno zaduženje OZO jednom zaposleniku.'
                )
                ->modalSubmitActionLabel(
                    'Potvrdi uvoz'
                )
                ->steps([
                    Step::make('Excel datoteka')
                        ->description(
                            'Učitavanje datoteke'
                        )
                        ->schema([
                            Placeholder::make(
                                'import_help'
                            )
                                ->label(
                                    'Upute za pripremu Excela'
                                )
                                ->content(
                                    'Zaglavlje mora biti unutar prvih 10 redaka. '
                                    . 'Obavezni stupci: OIB, Naziv OZO i Datum izdavanja. '
                                    . 'OIB u Excelu preporučujemo upisivati kao tekst. '
                                    . 'Ime i prezime služi samo kao pomoć i import ga ne koristi. '
                                    . 'Opcionalni stupci: HRN EN / Norma, Veličina, '
                                    . 'Rok uporabe (mjeseci) i Datum vraćanja. '
                                    . 'Primjer datuma: 18.12.2026.'
                                ),

                            Placeholder::make(
                                'registry_help'
                            )
                                ->label(
                                    'Povezivanje s Registrom OZO'
                                )
                                ->content(
                                    'Zaposlenik mora već postojati u modulu Zaposlenici. '
                                    . 'Ako se OZO pronađe u aktivnom Registru OZO, '
                                    . 'zaduženje će biti povezano s registrom. '
                                    . 'U suprotnom se uvozi kao ručno definirana OZO. '
                                    . 'Za nova zaduženja prazan rok uporabe ili nula '
                                    . 'preuzimaju rok iz aktivnog Registra, ako postoji.'
                                ),

                            FileUpload::make(
                                'excel_file'
                            )
                                ->label(
                                    'Excel datoteka'
                                )
                                ->disk(
                                    'local'
                                )
                                ->storeFiles(false)
                                ->maxSize(10240)
                                ->acceptedFileTypes([
                                    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                    'application/vnd.ms-excel',
                                ])
                                ->required(),
                        ])
                        ->afterValidation(
                            function (Get $get): void {
                                $this->excelImportToken =
                                    null;

                                try {
                                    $file =
                                        $this->resolveExcelImportFile(
                                            $get('excel_file')
                                        );

                                    $this->excelImportToken =
                                        app(
                                            ExcelImportService::class
                                        )->prepare(
                                            'ppe_logs',
                                            $file->getRealPath()
                                        );
                                } catch (\Throwable $e) {
                                    $this->haltExcelImport(
                                        $e
                                    );
                                }
                            }
                        ),

                    Step::make(
                        'Pregled i potvrda'
                    )
                        ->description(
                            'Provjera i potvrda spremanja'
                        )
                        ->schema([
                            Placeholder::make(
                                'import_preview'
                            )
                                ->hiddenLabel()
                                ->content(
                                    fn () => view(
                                        'filament.imports.preview',
                                        [
                                            'preview' =>
                                                app(
                                                    ExcelImportService::class
                                                )->current(
                                                    $this->excelImportToken,
                                                    'ppe_logs'
                                                ),
                                        ]
                                    )
                                ),

                            Placeholder::make(
                                'manual_equipment_info'
                            )
                                ->label(
                                    'Ručno definirana OZO'
                                )
                                ->content(
                                    function (): string {
                                        $preview =
                                            app(
                                                ExcelImportService::class
                                            )->current(
                                                $this->excelImportToken,
                                                'ppe_logs'
                                            );

                                        $count =
                                            (int) (
                                                $preview['manual_equipment_count']
                                                ?? 0
                                            );

                                        return
                                            "Nova zaduženja ili zaduženja za ažuriranje bez veze s Registrom: {$count}. "
                                            . 'Konačan broj uvezenih zaduženja ovisi o odabranom načinu uvoza.';
                                    }
                                ),

                            Radio::make(
                                'import_mode'
                            )
                                ->label(
                                    'Način uvoza'
                                )
                                ->options([
                                    'new_only' =>
                                        'Uvoz samo novih zaduženja',

                                    'new_and_update' =>
                                        'Uvoz novih i ažuriranje postojećih zaduženja',
                                ])
                                ->default('new_only')
                                ->required(),

                            Placeholder::make(
                                'update_help'
                            )
                                ->hiddenLabel()
                                ->content(
                                    'Uvoz ne mijenja postojeće potpise. '
                                    . 'Pri ažuriranju prazna opcionalna polja čuvaju postojeće podatke. '
                                    . 'Prazan datum vraćanja ne poništava već evidentirani povrat OZO.'
                                ),
                        ]),
                ])
                ->action(
                    function (
                        array $data
                    ): void {
                        try {
                            $file =
                                $this->resolveExcelImportFile(
                                    $data['excel_file']
                                    ?? null
                                );

                            $counts =
                                app(
                                    ExcelImportService::class
                                )->confirm(
                                    'ppe_logs',
                                    $file->getRealPath(),
                                    $this->excelImportToken,
                                    $data['import_mode']
                                        ?? 'new_only'
                                );

                            $total =
                                $counts['created']
                                + $counts['updated']
                                + $counts['unchanged']
                                + $counts['skipped'];

                            $this->excelImportToken =
                                null;

                            $notification =
                                Notification::make()
                                    ->title(
                                        'Uvoz Upisnika OZO je završen'
                                    )
                                    ->body(
                                        "Ukupno obrađeno: {$total}\n"
                                        . "Nova zaduženja: {$counts['created']}\n"
                                        . "Ažurirana zaduženja: {$counts['updated']}\n"
                                        . "Bez promjene: {$counts['unchanged']}\n"
                                        . "Preskočeni redovi: {$counts['skipped']}\n"
                                        . "Novi Upisnici OZO: {$counts['logs_created']}\n"
                                        . "Ažurirani Upisnici OZO: {$counts['logs_updated']}\n"
                                        . "Uvezena ili ažurirana ručna OZO: {$counts['manual_equipment']}"
                                    );

                            if (
                                $counts['skipped'] > 0
                            ) {
                                $notification->warning();
                            } else {
                                $notification->success();
                            }

                            $notification->send();

                            $this->resetTable();
                        } catch (\Throwable $e) {
                            $this->haltExcelImport(
                                $e
                            );
                        }
                    }
                ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Privremena Excel datoteka
    |--------------------------------------------------------------------------
    */

    private function resolveExcelImportFile(
        mixed $file
    ): TemporaryUploadedFile {
        if (is_array($file)) {
            $file =
                collect($file)->first();
        }

        if (
            ! $file instanceof
                TemporaryUploadedFile
            || ! is_file(
                $file->getRealPath()
            )
        ) {
            throw new DomainException(
                'Privremena Excel datoteka nije dostupna. '
                . 'Ponovno učitajte datoteku.'
            );
        }

        return $file;
    }

    /*
    |--------------------------------------------------------------------------
    | Sigurno zaustavljanje uvoza
    |--------------------------------------------------------------------------
    */

    private function haltExcelImport(
        \Throwable $e
    ): never {
        if ($e instanceof DomainException) {
            $message =
                $e->getMessage();
        } else {
            report($e);

            $message =
                'Uvoz nije moguće izvršiti. '
                . 'Provjerite ovlasti ili ispravnost datoteke.';
        }

        Notification::make()
            ->title(
                'Uvoz nije izvršen'
            )
            ->body(
                $message
            )
            ->danger()
            ->send();

        throw new Halt();
    }
}