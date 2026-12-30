<?php

namespace App\Filament\Resources\Fires\Pages;

use App\Exports\FiresExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\Fires\FireResource;
use App\Filament\Resources\Pages\BaseListRecords;
use App\Services\ExcelImport\ExcelImportService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ListFires extends BaseListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        FireResource::class;

    #[Locked]
    public ?string $excelImportToken = null;

    /**
     * Filteri tablice odnose se na periodičko ispitivanje.
     * Pregled s nadzorne ploče obuhvaća i redovne preglede.
     */
    protected function getFilterRequiredColumns(): array
    {
        if (in_array($this->getFireOverview(), ['isteklo', 'uskoro'], true)) {
            return [
                'examination_valid_until',
                'regular_examination_valid_until',
            ];
        }

        if (
            $this->hasColumnVisibilityToggleFilter('examination_validity_expired')
            || $this->hasColumnVisibilityToggleFilter('examination_validity_expiring')
        ) {
            return ['examination_valid_until'];
        }

        return [];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'screen-2xl';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Dodaj Vatrogasni aparat')
                ->icon('heroicon-o-plus'),

            Actions\Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->action(function () {
                    $fires = $this
                        ->getFilteredSortedTableQuery()
                        ->get();

                    $pdf = Pdf::loadView(
                        'pdf.fires',
                        [
                            'fires' => $fires,
                        ]
                    )
                        ->setPaper(
                            'a4',
                            'landscape'
                        )
                        ->setOptions([
                            'isHtml5ParserEnabled' =>
                                true,
                            'isRemoteEnabled' =>
                                true,
                            'isPhpEnabled' =>
                                true,
                            'dpi' =>
                                96,
                            'defaultFont' =>
                                'DejaVu Sans',
                        ]);

                    return response()
                        ->streamDownload(
                            function () use ($pdf) {
                                echo $pdf->output();
                            },
                            'vatrogasni-aparati-'
                                . now()->format(
                                    'Y-m-d'
                                )
                                . '.pdf'
                        );
                }),

            Actions\Action::make('export_excel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->action(function () {
                    $fireIds = $this
                        ->getFilteredSortedTableQuery()
                        ->pluck('fires.id')
                        ->toArray();

                    return Excel::download(
                        new FiresExport(
                            $fireIds
                        ),
                        'vatrogasni-aparati-'
                            . now()->format(
                                'Y-m-d'
                            )
                            . '.xlsx'
                    );
                }),

            Actions\Action::make('import_excel')
                ->label('Uvoz iz Excela')
                ->icon('heroicon-o-document-arrow-up')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        auth()->user()?->isSuperAdmin() !== true
                        && FireResource::canCreate()
                )
                ->modalHeading('Uvoz vatrogasnih aparata iz Excela')
                ->modalSubmitActionLabel('Potvrdi uvoz')
                ->steps([
                    Step::make('Excel datoteka')
                        ->description('Učitavanje datoteke')
                        ->schema([
                            Placeholder::make('import_help')
                                ->label('Upute za pripremu Excela')
                                ->content(
                                    'Zaglavlje mora biti u četvrtom retku, '
                                    . 'a podaci počinju od petog retka. '
                                    . 'Obvezni stupci: Mjesto, Datum periodičkog servisa, '
                                    . 'Vrijedi do i Datum redovnog pregleda. '
                                    . 'Potreban je barem jedan identifikator: tvornički broj / godina proizvodnje ili serijski broj evidencijske naljepnice. '
                                    . 'Primjer datuma: 18.12.2026.'
                                ),

                            FileUpload::make('excel_file')
                                ->label('Excel datoteka')
                                ->disk('local')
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
                                $this->excelImportToken = null;

                                try {
                                    $file = $this->resolveExcelImportFile(
                                        $get('excel_file')
                                    );

                                    $this->excelImportToken =
                                        app(ExcelImportService::class)
                                            ->prepare(
                                                'fires',
                                                $file->getRealPath()
                                            );
                                } catch (\Throwable $e) {
                                    $this->haltExcelImport($e);
                                }
                            }
                        ),

                    Step::make('Pregled i potvrda')
                        ->description(
                            'Provjera i potvrda spremanja'
                        )
                        ->schema([
                            Placeholder::make('import_preview')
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
                                                    'fires'
                                                ),
                                        ]
                                    )
                                ),

                            Radio::make('import_mode')
                                ->label('Način uvoza')
                                ->options(
                                    function (): array {
                                        $options = [
                                            'new_only' =>
                                                'Uvoz samo novih zapisa',
                                        ];

                                        if (
                                            FireResource::canUpdateModuleRecord()
                                        ) {
                                            $options['new_and_update'] =
                                                'Uvoz novih i ažuriranje postojećih zapisa';
                                        }

                                        return $options;
                                    }
                                )
                                ->default('new_only')
                                ->required(),
                        ]),
                ])
                ->action(function (array $data): void {
                    try {
                        $file = $this->resolveExcelImportFile(
                            $data['excel_file'] ?? null
                        );

                        $counts = app(
                            ExcelImportService::class
                        )->confirm(
                            'fires',
                            $file->getRealPath(),
                            $this->excelImportToken,
                            $data['import_mode'] ?? 'new_only'
                        );

                        $total =
                            $counts['created']
                            + $counts['updated']
                            + $counts['unchanged']
                            + $counts['skipped'];

                        $this->excelImportToken = null;

                        $notification = Notification::make()
                            ->title(
                                'Uvoz vatrogasnih aparata je završen'
                            )
                            ->body(
                                "Ukupno obrađeno: {$total}\n"
                                . "Novi zapisi: {$counts['created']}\n"
                                . "Ažurirani zapisi: {$counts['updated']}\n"
                                . "Bez promjene: {$counts['unchanged']}\n"
                                . "Preskočeni redovi: {$counts['skipped']}"
                            );

                        if ($counts['skipped'] > 0) {
                            $notification->warning();
                        } else {
                            $notification->success();
                        }

                        $notification->send();

                        $this->resetTable();
                    } catch (\Throwable $e) {
                        $this->haltExcelImport($e);
                    }
                }),
        ];
    }

    private function resolveExcelImportFile(
        mixed $file
    ): TemporaryUploadedFile {
        if (is_array($file)) {
            $file = collect($file)->first();
        }

        if (
            ! $file instanceof TemporaryUploadedFile
            || ! is_file($file->getRealPath())
        ) {
            throw new DomainException(
                'Privremena Excel datoteka nije dostupna. Ponovno učitajte datoteku.'
            );
        }

        return $file;
    }

    private function haltExcelImport(
        \Throwable $e
    ): never {
        if ($e instanceof DomainException) {
            $message = $e->getMessage();
        } else {
            report($e);

            $message =
                'Uvoz nije moguće izvršiti. '
                . 'Provjerite ovlasti ili ispravnost datoteke.';
        }

        Notification::make()
            ->title('Uvoz nije izvršen')
            ->body($message)
            ->danger()
            ->send();

        throw new Halt();
    }

    /**
     * Isti pregled s nadzorne ploče koristi se za upit i vidljivost kolona.
     */
    protected function getFireOverview(): mixed
    {
        return request()->query(
                'pregled'
            )
            ?? data_get(
                request()->query(),
                'tableFilters.pregled.value'
            )
            ?? data_get(
                request()->query(),
                'filters.pregled.value'
            );
    }

    protected function getTableQuery(): Builder
    {
        $query =
            parent::getTableQuery();

        $pregled = $this->getFireOverview();

        return match ($pregled) {
            'uskoro' =>
                $query->where(
                    function (
                        Builder $q
                    ) {
                        $q
                            ->where(
                                function (
                                    Builder $qq
                                ) {
                                    $qq
                                        ->whereDate(
                                            'examination_valid_until',
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            'examination_valid_until',
                                            '<=',
                                            Carbon::today()
                                                ->addDays(
                                                    30
                                                )
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    Builder $qq
                                ) {
                                    $qq
                                        ->whereNotNull(
                                            'regular_examination_valid_from'
                                        )
                                        ->whereDate(
                                            \DB::raw(
                                                'DATE_ADD(regular_examination_valid_from, INTERVAL 3 MONTH)'
                                            ),
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            \DB::raw(
                                                'DATE_ADD(regular_examination_valid_from, INTERVAL 3 MONTH)'
                                            ),
                                            '<=',
                                            Carbon::today()
                                                ->addDays(
                                                    30
                                                )
                                        );
                                }
                            );
                    }
                ),

            'isteklo' =>
                $query->where(
                    function (
                        Builder $q
                    ) {
                        $q
                            ->whereDate(
                                'examination_valid_until',
                                '<',
                                Carbon::today()
                            )
                            ->orWhere(
                                function (
                                    Builder $qq
                                ) {
                                    $qq
                                        ->whereNotNull(
                                            'regular_examination_valid_from'
                                        )
                                        ->whereDate(
                                            \DB::raw(
                                                'DATE_ADD(regular_examination_valid_from, INTERVAL 3 MONTH)'
                                            ),
                                            '<',
                                            Carbon::today()
                                        );
                                }
                            );
                    }
                ),

            default =>
                $query,
        };
    }
}