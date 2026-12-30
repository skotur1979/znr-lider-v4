<?php

namespace App\Filament\Resources\Miscellaneouses\Pages;

use App\Exports\MiscellaneousesExport;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Filament\Resources\Miscellaneouses\MiscellaneousResource;
use App\Filament\Resources\Pages\BaseListRecords;
use App\Services\ExcelImport\ExcelImportService;
use Barryvdh\DomPDF\Facade\Pdf;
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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ListMiscellaneouses extends BaseListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        MiscellaneousResource::class;

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    #[Locked]
    public ?string $excelImportToken = null;

    /**
     * Aktivni filter kategorije i filteri rokova privremeno prikazuju
     * pripadajuće kolone, bez promjene korisničkih postavki.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        if ($this->hasColumnVisibilityFilterValue('category_id')) {
            $columns[] = 'category.name';
        }

        if (
            $this->hasColumnVisibilityToggleFilter('examination_validity_expired')
            || $this->hasColumnVisibilityToggleFilter('examination_validity_expiring')
            || in_array($this->getMiscellaneousOverview(), ['isteklo', 'uskoro'], true)
        ) {
            $columns[] = 'examination_valid_until';
        }

        return $columns;
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Dodaj ispitivanje')
                ->icon('heroicon-o-plus')
                ->color('warning')
                ->before(
                    MiscellaneousResource::beforeModulePermission(
                        'create'
                    )
                ),

            Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('warning')
                ->action(function () {
                    if (
                        ! MiscellaneousResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    $miscellaneouses = $this
                        ->getFilteredSortedTableQuery()
                        ->with('category')
                        ->get();

                    $pdf = Pdf::loadView(
                        'pdf.miscellaneouses',
                        compact('miscellaneouses')
                    )
                        ->setPaper('a4', 'landscape')
                        ->setOptions([
                            'isHtml5ParserEnabled' => true,
                            'isRemoteEnabled' => true,
                            'isPhpEnabled' => true,
                            'dpi' => 96,
                            'defaultFont' => 'DejaVu Sans',
                        ]);

                    return response()->streamDownload(
                        fn () => print($pdf->output()),
                        'ostala-ispitivanja-'
                            . now()->format('Y-m-d')
                            . '.pdf'
                    );
                }),

            Action::make('export_excel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->action(function () {
                    if (
                        ! MiscellaneousResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    $recordIds = $this
                        ->getFilteredSortedTableQuery()
                        ->pluck('miscellaneouses.id')
                        ->toArray();

                    return Excel::download(
                        new MiscellaneousesExport(
                            $recordIds
                        ),
                        'ostala-ispitivanja-'
                            . now()->format('Y-m-d')
                            . '.xlsx'
                    );
                }),

            Action::make('import_excel')
                ->label('Uvoz iz Excela')
                ->icon('heroicon-o-document-arrow-up')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        auth()->user()?->isSuperAdmin() !== true
                        && MiscellaneousResource::canCreate()
                        && MiscellaneousResource::allowsModulePermission(
                            'update'
                        )
                )
                ->modalHeading('Uvoz ostalih ispitivanja iz Excela')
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
                                    . 'Obvezni stupci: Naziv, Kategorija, Vrijedi od i Vrijedi do. '
                                    . 'Nove kategorije kreiraju se tek nakon potvrde uvoza i samo ako imate odgovarajuću ovlast. '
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
                                                'miscellaneous',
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
                                                    'miscellaneous'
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
                                            MiscellaneousResource::allowsModulePermission(
                                                'update'
                                            )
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
                            'miscellaneous',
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
                                'Uvoz ostalih ispitivanja je završen'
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
    protected function getMiscellaneousOverview(): mixed
    {
        return request()->query('pregled')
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
        $query = parent::getTableQuery();

        $pregled = $this->getMiscellaneousOverview();

        return match ($pregled) {
            'uskoro' => $query
                ->whereDate(
                    'examination_valid_until',
                    '>=',
                    Carbon::today()
                )
                ->whereDate(
                    'examination_valid_until',
                    '<=',
                    Carbon::today()->addDays(30)
                ),

            'isteklo' => $query
                ->whereDate(
                    'examination_valid_until',
                    '<',
                    Carbon::today()
                ),

            default => $query,
        };
    }
}