<?php

namespace App\Filament\Resources\PPEEquipment\Pages;

use App\Exports\PPEEquipmentExport;
use App\Filament\Resources\PPEEquipment\PPEEquipmentResource;
use App\Services\ExcelImport\ExcelImportService;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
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

class ListPPEEquipment extends ListRecords
{
    protected static string $resource =
        PPEEquipmentResource::class;

    #[Locked]
    public ?string $excelImportToken = null;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nova OZO oprema')
                ->icon('heroicon-o-plus')
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        PPEEquipmentResource::canCreate()
                )
                ->url(
                    PPEEquipmentResource::getUrl(
                        'create'
                    )
                ),

            Action::make('export_excel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->visible(
                    fn (): bool =>
                        PPEEquipmentResource::canViewAny()
                )
                ->action(
                    function () {
                        abort_unless(
                            PPEEquipmentResource::canViewAny(),
                            403
                        );

                        $ids =
                            $this
                                ->getFilteredSortedTableQuery()
                                ->pluck(
                                    'ppe_equipments.id'
                                )
                                ->toArray();

                        return Excel::download(
                            new PPEEquipmentExport(
                                $ids
                            ),
                            'registar-ozo-'
                            . now()->format(
                                'Y-m-d'
                            )
                            . '.xlsx'
                        );
                    }
                ),

            /*
            |--------------------------------------------------------------------------
            | EXCEL IMPORT – PREVIEW AND CONFIRMATION
            |--------------------------------------------------------------------------
            */

            Action::make('import_excel')
                ->label('Uvoz iz Excela')
                ->icon(
                    'heroicon-o-document-arrow-up'
                )
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        auth()->user()?->isSuperAdmin() !== true
                        && PPEEquipmentResource::canCreate()
                        && PPEEquipmentResource::allowsModulePermission(
                            'update'
                        )
                        && auth()->user()?->hasModulePermission(
                            'ppe_logs',
                            'create'
                        ) === true
                        && auth()->user()?->hasModulePermission(
                            'ppe_logs',
                            'update'
                        ) === true
                )
                ->modalHeading(
                    'Uvoz Registra OZO iz Excela'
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
                                    'Zaglavlje mora biti u prvom retku, '
                                    . 'a podaci počinju od drugog retka. '
                                    . 'Obvezni stupac: Naziv OZO. '
                                    . 'Dodatni stupci: HRN EN / Norma i Rok uporabe (mjeseci). '
                                    . 'Rok uporabe mora biti cijeli broj od 0 do 120 mjeseci ili prazna vrijednost. '
                                    . 'Primjer roka uporabe: 12.'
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
                                $this->excelImportToken = null;

                                try {
                                    $file = $this->resolveExcelImportFile(
                                        $get('excel_file')
                                    );

                                    $this->excelImportToken =
                                        app(
                                            ExcelImportService::class
                                        )->prepare(
                                            'ppe_equipment',
                                            $file->getRealPath()
                                        );
                                } catch (\Throwable $e) {
                                    $this->haltExcelImport($e);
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
                                                    'ppe_equipment'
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
                                ->helperText(
                                    'Postojećim zapisima moguće je ažurirati normu i rok uporabe. Status aktivnosti i postojeći prilozi neće se mijenjati.'
                                )
                                ->default('new_only')
                                ->required(),
                        ]),
                ])
                ->action(
                    function (
                        array $data
                    ): void {
                        try {
                            $file = $this->resolveExcelImportFile(
                                $data['excel_file'] ?? null
                            );

                            $counts = app(
                                ExcelImportService::class
                            )->confirm(
                                'ppe_equipment',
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
                                    'Uvoz Registra OZO je završen'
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
                    }
                ),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | EXCEL IMPORT HELPERS
    |--------------------------------------------------------------------------
    */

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
            ->title(
                'Uvoz Registra OZO nije izvršen'
            )
            ->body($message)
            ->danger()
            ->send();

        throw new Halt();
    }
}