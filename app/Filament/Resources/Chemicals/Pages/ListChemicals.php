<?php

namespace App\Filament\Resources\Chemicals\Pages;

use App\Exports\ChemicalsExport;
use App\Filament\Resources\Chemicals\ChemicalResource;
use App\Filament\Resources\Concerns\ShowsFilterColumns;
use App\Services\ExcelImport\ExcelImportService;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Exceptions\Halt;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ListChemicals extends ListRecords
{
    use ShowsFilterColumns;

    protected static string $resource =
        ChemicalResource::class;

    #[Locked]
    public ?string $excelImportToken = null;

    /**
     * Filter mjesta upotrebe privremeno prikazuje pripadajuću kolonu.
     */
    protected function getFilterRequiredColumns(): array
    {
        return $this->hasColumnVisibilityFilterValue('usage_location')
            ? ['usage_location']
            : [];
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Nova kemikalija')
                ->icon('heroicon-o-plus')
                ->visible(
                    fn (): bool =>
                        ChemicalResource::canCreate()
                ),

            Actions\Action::make(
                'export_pdf'
            )
                ->label('Izvoz u PDF')
                ->icon(
                    'heroicon-o-arrow-down-tray'
                )
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        ChemicalResource::
                            allowsModulePermission(
                                'view'
                            )
                )
                ->action(
                    function () {
                        if (
                            ! ChemicalResource::
                                allowsModulePermission(
                                    'view'
                                )
                        ) {
                            abort(403);
                        }

                        $chemicals =
                            $this
                                ->getFilteredSortedTableQuery()
                                ->get();

                        $pdf =
                            Pdf::loadView(
                                'pdf.chemicals',
                                compact(
                                    'chemicals'
                                )
                            )
                                ->setPaper(
                                    'a4',
                                    'landscape'
                                )
                                ->setOptions([
                                    'isHtml5ParserEnabled' =>
                                        true,

                                    /*
                                     * Ostavljen remote jer
                                     * postojeći PDF može koristiti
                                     * asset() URL-ove za GHS slike.
                                     */
                                    'isRemoteEnabled' =>
                                        true,

                                    /*
                                     * Blade je već renderiran
                                     * prije DomPDF-a.
                                     */
                                    'isPhpEnabled' =>
                                        false,

                                    'dpi' =>
                                        96,

                                    'defaultFont' =>
                                        'DejaVu Sans',
                                ]);

                        return response()
                            ->streamDownload(
                                fn () =>
                                    print(
                                        $pdf->output()
                                    ),
                                'kemikalije-'
                                    . now()->format(
                                        'Y-m-d'
                                    )
                                    . '.pdf'
                            );
                    }
                ),

            Actions\Action::make(
                'export_excel'
            )
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->visible(
                    fn (): bool =>
                        ChemicalResource::
                            allowsModulePermission(
                                'view'
                            )
                )
                ->action(
                    function () {
                        if (
                            ! ChemicalResource::
                                allowsModulePermission(
                                    'view'
                                )
                        ) {
                            abort(403);
                        }

                        $chemicalIds =
                            $this
                                ->getFilteredSortedTableQuery()
                                ->pluck(
                                    'chemicals.id'
                                )
                                ->map(
                                    fn ($id) =>
                                        (int) $id
                                )
                                ->values()
                                ->toArray();

                        return Excel::download(
                            new ChemicalsExport(
                                $chemicalIds
                            ),
                            'kemikalije-'
                                . now()->format(
                                    'Y-m-d'
                                )
                                . '.xlsx'
                        );
                    }
                ),

            Actions\Action::make(
                'import_excel'
            )
                ->label('Uvoz iz Excela')
                ->icon(
                    'heroicon-o-document-arrow-up'
                )
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        auth()
                            ->user()
                            ?->isSuperAdmin()
                            !== true
                        && ChemicalResource::
                            allowsModulePermission(
                                'create'
                            )
                        && ChemicalResource::
                            allowsModulePermission(
                                'update'
                            )
                )
                ->modalHeading(
                    'Uvoz kemikalija iz Excela'
                )
                ->modalSubmitActionLabel(
                    'Potvrdi uvoz'
                )
                ->steps([
                    Step::make(
                        'Excel datoteka'
                    )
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
                                    'Zaglavlje mora biti u četvrtom retku, '
                                    . 'a podaci počinju od petog retka. '
                                    . 'Obvezni stupac: Ime proizvoda. '
                                    . 'Mjesto upotrebe obvezno je za nove kemikalije. '
                                    . 'Identifikacija zapisa temelji se na imenu '
                                    . 'proizvoda i CAS broju. '
                                    . 'Primjer datuma STL/HZJZ: 18.12.2026.'
                                ),

                            FileUpload::make(
                                'excel_file'
                            )
                                ->label(
                                    'Excel datoteka'
                                )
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
                                            'chemicals',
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
                                                    'chemicals'
                                                ),
                                        ]
                                    )
                                ),

                            Radio::make(
                                'import_mode'
                            )
                                ->label(
                                    'Način uvoza'
                                )
                                ->options([
                                    'new_only' =>
                                        'Uvoz samo novih zapisa',

                                    'new_and_update' =>
                                        'Uvoz novih i ažuriranje postojećih zapisa',
                                ])
                                ->default('new_only')
                                ->required(),
                        ]),
                ])
                ->action(
                    function (array $data): void {
                        try {
                            $file =
                                $this->resolveExcelImportFile(
                                    $data['excel_file']
                                        ?? null
                                );

                            $counts = app(
                                ExcelImportService::class
                            )->confirm(
                                'chemicals',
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
                                        'Uvoz kemikalija je završen'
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
                            $this->haltExcelImport(
                                $e
                            );
                        }
                    }
                ),
        ];
    }

    /**
     * Dohvaća privremenu Livewire datoteku.
     *
     * Datoteka ostaje privremena do završetka
     * postupka uvoza.
     */
    private function resolveExcelImportFile(
        mixed $file
    ): TemporaryUploadedFile {
        if (is_array($file)) {
            $file = collect($file)->first();
        }

        if (
            ! $file instanceof TemporaryUploadedFile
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
            ->title(
                'Uvoz nije izvršen'
            )
            ->body($message)
            ->danger()
            ->send();

        throw new Halt();
    }
}