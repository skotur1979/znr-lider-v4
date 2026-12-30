<?php

namespace App\Filament\Resources\Employees\Pages;

use App\Exports\EmployeesExport;
use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\Pages\BaseListRecords;
use App\Models\Employee;
use App\Services\EmployeeDossierService;
use App\Services\ExcelImport\ExcelImportService;
use App\Support\EmployeePdfColumns;
use Barryvdh\DomPDF\Facade\Pdf;
use DomainException;
use Filament\Actions;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Maatwebsite\Excel\Facades\Excel;

class ListEmployees extends BaseListRecords
{
    protected static string $resource =
        EmployeeResource::class;

    #[Locked]
    public ?string $excelImportToken = null;

    #[Locked]
    public ?string $educationDeadlineView = null;

    public function mount(): void
    {
        $pregled = request()->query('pregled');

        $this->educationDeadlineView = in_array(
            $pregled,
            [
                'certificates_expired',
                'certificates_expiring',
            ],
            true
        ) ? $pregled : null;

        parent::mount();
    }

    #[Unexposed]
    public function getEducationDeadlineView(): ?string
    {
        return in_array(
            $this->educationDeadlineView,
            [
                'certificates_expired',
                'certificates_expiring',
            ],
            true
        ) ? $this->educationDeadlineView : null;
    }

    public function getMaxContentWidth(): ?string
    {
        return 'full';
    }

    /*
    |--------------------------------------------------------------------------
    | AUTOMATSKI PRIKAZ KOLONA PREMA AKTIVNIM FILTERIMA
    |--------------------------------------------------------------------------
    |
    | Aktivni filter privremeno prikazuje odgovarajuću kolonu.
    |
    | Postavke korisnika za odabir kolona ne mijenjaju se.
    | Nakon uklanjanja filtera primjenjuje se prethodni odabir.
    |
    */

    #[Unexposed]
    public function isTableColumnToggledHidden(
        string $name
    ): bool {

        if ($this->getEducationDeadlineView() !== null) {
            return ! in_array(
                $name,
                [
                    'name',
                    'workplace',
                    'organization_unit',
                    'education_deadline_summary',
                ],
                true
            );
        }

        $validityStatus = data_get(
            $this->getTableFilterState('validity_status'),
            'value'
        );

        $requiredColumn = match ($validityStatus) {
            'medical_expired',
            'medical_expiring',
            'medical_valid',
            'medical_missing' =>
                'medical_examination_valid_until',

            'znr_expired',
            'znr_expiring',
            'znr_recorded',
            'znr_missing' =>
                'occupational_safety_valid_from',

            'fire_protection_expired',
            'fire_protection_expiring',
            'fire_protection_recorded',
            'fire_protection_missing' =>
                'fire_protection_valid_from',

            'fire_protection_statement_recorded',
            'fire_protection_statement_missing' =>
                'fire_protection_statement_at',

            'evacuation_recorded',
            'evacuation_missing' =>
                'evacuation_valid_from',

            'toxicology_expired',
            'toxicology_expiring',
            'toxicology_valid',
            'toxicology_missing' =>
                'toxicology_valid_until',

            'first_aid_recorded',
            'first_aid_missing' =>
                'first_aid_valid_from',

            'flammable_expired',
            'flammable_expiring',
            'flammable_valid',
            'flammable_missing' =>
                'handling_flammable_materials_valid_until',

            'authorization_expired',
            'authorization_expiring',
            'authorization_valid',
            'authorization_missing' =>
                'employers_authorization_valid_until',

            default => null,
        };

        if ($name === $requiredColumn) {
            return false;
        }

        $filterColumns = [
            'workplace' => 'workplace',
            'organization_unit' => 'organization_unit',
            'certificate' => 'certificates',
            'alcohol_test_status' => 'latestAlcoholTest.test_date',
        ];

        foreach ($filterColumns as $filter => $column) {
            if (
                $name === $column
                && filled(
                    data_get(
                        $this->getTableFilterState($filter),
                        'value'
                    )
                )
            ) {
                return false;
            }
        }

        return parent::isTableColumnToggledHidden($name);
    }

    protected function handleTableFilterUpdates(): void
    {
        parent::handleTableFilterUpdates();

        $this->getTable()->flushCachedVisibleColumns();
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label('Novi Zaposlenik')
                ->icon('heroicon-o-plus')
                ->before(
                    EmployeeResource::beforeModulePermission(
                        'create'
                    )
                ),

            /*
            |--------------------------------------------------------------------------
            | ZNR DOSJE – PREGLED
            |--------------------------------------------------------------------------
            */

            Actions\Action::make(
                'employee_dossier'
            )
                ->label(
                    'ZNR dosje / Izvještaj'
                )
                ->icon(
                    'heroicon-o-identification'
                )
                ->color('info')
                ->visible(
                    fn (): bool =>
                        EmployeeResource::allowsModulePermission(
                            'view'
                        )
                )
                ->form([
                    Select::make(
                        'employee_id'
                    )
                        ->label(
                            'Odaberi zaposlenika'
                        )
                        ->options(
                            fn (): array =>
                                $this
                                    ->employeeDossierOptions()
                        )
                        ->searchable()
                        ->preload()
                        ->required(),
                ])
                ->modalHeading(
                    'ZNR dosje zaposlenika'
                )
                ->modalDescription(
                    'Odaberi zaposlenika čiji ZNR dosje želiš otvoriti.'
                )
                ->modalSubmitActionLabel(
                    'Otvori dosje'
                )
                ->action(
                    function (
                        array $data
                    ) {
                        if (
                            ! EmployeeResource::allowsModulePermission(
                                'view'
                            )
                        ) {
                            return null;
                        }

                        $employee =
                            $this
                                ->findDossierEmployee(
                                    $data[
                                        'employee_id'
                                    ]
                                );

                        return redirect(
                            EmployeeResource::getUrl(
                                'dossier',
                                [
                                    'record' =>
                                        $employee,
                                ]
                            )
                        );
                    }
                ),

            /*
            |--------------------------------------------------------------------------
            | ZNR DOSJE – DIREKTNI PDF
            |--------------------------------------------------------------------------
            */

            Actions\Action::make(
                'employee_dossier_pdf'
            )
                ->label(
                    'ZNR dosje PDF'
                )
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('gray')
                ->visible(
                    fn (): bool =>
                        EmployeeResource::allowsModulePermission(
                            'view'
                        )
                )
                ->form([
                    Select::make(
                        'employee_id'
                    )
                        ->label(
                            'Odaberi zaposlenika'
                        )
                        ->options(
                            fn (): array =>
                                $this
                                    ->employeeDossierOptions()
                        )
                        ->searchable()
                        ->preload()
                        ->required(),
                ])
                ->modalHeading(
                    'Izvoz ZNR dosjea u PDF'
                )
                ->modalDescription(
                    'Odaberi zaposlenika čiji ZNR dosje želiš izvesti.'
                )
                ->modalSubmitActionLabel(
                    'Izvezi PDF'
                )
                ->action(
                    function (
                        array $data
                    ) {
                        if (
                            ! EmployeeResource::allowsModulePermission(
                                'view'
                            )
                        ) {
                            return null;
                        }

                        $employee =
                            $this
                                ->findDossierEmployee(
                                    $data[
                                        'employee_id'
                                    ]
                                );

                        $dossier =
                            app(
                                EmployeeDossierService::class
                            )->build(
                                $employee
                            );

                        $pdf =
                            Pdf::loadView(
                                'pdf.employee-dossier',
                                $dossier
                            )
                                ->setPaper(
                                    'a4',
                                    'portrait'
                                )
                                ->setOptions([
                                    'isHtml5ParserEnabled' =>
                                        true,

                                    'isRemoteEnabled' =>
                                        false,

                                    'dpi' =>
                                        96,

                                    'defaultFont' =>
                                        'DejaVu Sans',
                                ]);

                        $fileName =
                            'znr-dosje-'
                            . Str::slug(
                                (string)
                                $employee->name
                            )
                            . '-'
                            . now()->format(
                                'Y-m-d'
                            )
                            . '.pdf';

                        return response()
                            ->streamDownload(
                                fn () =>
                                    print(
                                        $pdf->output()
                                    ),
                                $fileName
                            );
                    }
                ),

            Actions\Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon(
                    'heroicon-o-arrow-down-tray'
                )
                ->color('warning')
                ->action(function () {
                    if (
                        ! EmployeeResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    $tableColumns = $this
                        ->getTable()
                        ->getColumns();

                    $columnKeys = EmployeePdfColumns::selected(
                        fn (string $name): bool =>
                            isset($tableColumns[$name])
                            && ! $tableColumns[$name]->isHidden()
                            && ! $tableColumns[$name]->isToggledHidden()
                    );

                    $educationDeadlineView = $this->getEducationDeadlineView();

                    if ($educationDeadlineView !== null) {
                        $columnKeys = ['name', 'workplace', 'organization_unit', 'certificates'];
                    }

                    $query = $this
                        ->getFilteredSortedTableQuery();

                    if (in_array('certificates', $columnKeys, true)) {
                        $query->with('certificates');
                    }

                    if (
                        in_array('latestAlcoholTest.test_date', $columnKeys, true)
                        || in_array('latestAlcoholTest.result', $columnKeys, true)
                    ) {
                        $query->with('latestAlcoholTest');
                    }

                    $employees = $query->get();

                    $pdf = Pdf::loadView(
                        'pdf.employees',
                        compact(
                            'employees',
                            'columnKeys',
                            'educationDeadlineView'
                        )
                    )
                        ->setPaper(
                            EmployeePdfColumns::paper($columnKeys),
                            'landscape'
                        )
                        ->setOptions([
                            'isHtml5ParserEnabled' =>
                                true,

                            'isRemoteEnabled' =>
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
                            'zaposlenici-'
                                . now()->format(
                                    'Y-m-d'
                                )
                                . '.pdf'
                        );
                }),

            Actions\Action::make(
                'export_excel'
            )
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->action(function () {
                    if (
                        ! EmployeeResource::allowsModulePermission(
                            'view'
                        )
                    ) {
                        return null;
                    }

                    $employeeIds = $this
                        ->getFilteredSortedTableQuery()
                        ->pluck(
                            'employees.id'
                        )
                        ->toArray();

                    return Excel::download(
                        new EmployeesExport(
                            $employeeIds
                        ),
                        'zaposlenici-'
                            . now()->format(
                                'Y-m-d'
                            )
                            . '.xlsx'
                    );
                }),

            /*
            |--------------------------------------------------------------------------
            | EXCEL IMPORT – PREVIEW AND CONFIRMATION
            |--------------------------------------------------------------------------
            */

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
                        auth()->user()?->isSuperAdmin() !== true
                        && EmployeeResource::canCreate()
                        && auth()->user()?->hasModulePermission(
                            'employees',
                            'create'
                        ) === true
                )
                ->modalHeading(
                    'Uvoz zaposlenika iz Excela'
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
                                    'Zaglavlje mora biti u četvrtom retku, '
                                    . 'a podaci počinju od petog retka. '
                                    . 'Obvezni stupac: Ime i prezime. '
                                    . 'Preporučuje se unos OIB-a radi sigurnije identifikacije zaposlenika. '
                                    . 'Primjer datuma: 18.12.2026. '
                                    . 'Moguće je uvesti do 10 dodatnih certifikata po zaposleniku.'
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
                                            'employees',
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
                                                    'employees'
                                                ),
                                        ]
                                    )
                                ),

                            Placeholder::make(
                                'certificate_preview'
                            )
                                ->label(
                                    'Pregled dodatnih certifikata'
                                )
                                ->content(
                                    function (): string {
                                        $preview = app(
                                            ExcelImportService::class
                                        )->current(
                                            $this->excelImportToken,
                                            'employees'
                                        );

                                        if (! $preview) {
                                            return 'Pregled nije dostupan.';
                                        }

                                        $summary =
                                            $preview['certificate_summary']
                                            ?? [
                                                'created' => 0,
                                                'updated' => 0,
                                                'unchanged' => 0,
                                            ];

                                        return
                                            "Novi: {$summary['created']}"
                                            . " | Za ažuriranje: {$summary['updated']}"
                                            . " | Bez promjena: {$summary['unchanged']}"
                                            . '. Prikazani su certifikati iz valjanih redaka prije odabira načina uvoza.';
                                    }
                                ),

                            Radio::make(
                                'import_mode'
                            )
                                ->label(
                                    'Način uvoza'
                                )
                                ->options(
                                    function (): array {
                                        $options = [
                                            'new_only' =>
                                                'Uvoz samo novih zaposlenika',
                                        ];

                                        if (
                                            EmployeeResource::allowsModulePermission(
                                                'update'
                                            )
                                        ) {
                                            $options['new_and_update'] =
                                                'Uvoz novih i ažuriranje postojećih zaposlenika';
                                        }

                                        return $options;
                                    }
                                )
                                ->helperText(
                                    'Kod uvoza samo novih zaposlenika postojeći zaposlenici i njihovi certifikati neće se mijenjati.'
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
                                'employees',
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
                                    'Uvoz zaposlenika je završen'
                                )
                                ->body(
                                    "Ukupno obrađeno zaposlenika: {$total}\n"
                                    . "Novi zaposlenici: {$counts['created']}\n"
                                    . "Ažurirani zaposlenici: {$counts['updated']}\n"
                                    . "Bez promjene: {$counts['unchanged']}\n"
                                    . "Preskočeni redovi: {$counts['skipped']}\n\n"
                                    . "Novi certifikati: {$counts['certificates_created']}\n"
                                    . "Ažurirani certifikati: {$counts['certificates_updated']}\n"
                                    . "Certifikati bez promjene: {$counts['certificates_unchanged']}"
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
    | Excel import helpers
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
            ->title('Uvoz nije izvršen')
            ->body($message)
            ->danger()
            ->send();

        throw new Halt();
    }

    protected function getTableQuery(): Builder
    {
        $query =
            parent::getTableQuery();

        $pregled =
            $this->getEducationDeadlineView()
            ?? request()->query('pregled');

        if ($this->getEducationDeadlineView() !== null) {
            $query->with('certificates');
        }

        return match ($pregled) {
            'medical_expiring' =>
                $query
                    ->whereDate(
                        'medical_examination_valid_until',
                        '>=',
                        Carbon::today()
                    )
                    ->whereDate(
                        'medical_examination_valid_until',
                        '<=',
                        Carbon::today()
                            ->addDays(30)
                    ),

            'medical_expired' =>
                $query
                    ->whereDate(
                        'medical_examination_valid_until',
                        '<',
                        Carbon::today()
                    ),

            /*
             * Ostali rokovi koji uskoro
             * istječu.
             *
             * Prva pomoć namjerno nije ovdje
             * jer nema rok važenja.
             */
            'certificates_expiring' =>
                $query->where(
                    function (
                        Builder $query
                    ): void {
                        $query
                            ->whereHas(
                                'certificates',
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereDate(
                                            'valid_until',
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            'valid_until',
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
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNull(
                                            'occupational_safety_valid_from'
                                        )
                                        ->whereNotNull(
                                            'employeed_at'
                                        )
                                        ->whereDate(
                                            'employeed_at',
                                            '>=',
                                            Carbon::today()
                                                ->subDays(
                                                    60
                                                )
                                        )
                                        ->whereDate(
                                            'employeed_at',
                                            '<=',
                                            Carbon::today()
                                                ->subDays(
                                                    30
                                                )
                                        );
                                }
                            )
                            ->orWhere(
                                fn (Builder $q): Builder =>
                                    $q->fireProtectionTrainingExpiring()
                            )
                            ->orWhere(
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'toxicology_valid_until'
                                        )
                                        ->whereDate(
                                            'toxicology_valid_until',
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            'toxicology_valid_until',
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
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'handling_flammable_materials_valid_until'
                                        )
                                        ->whereDate(
                                            'handling_flammable_materials_valid_until',
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            'handling_flammable_materials_valid_until',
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
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'employers_authorization_valid_until'
                                        )
                                        ->whereDate(
                                            'employers_authorization_valid_until',
                                            '>=',
                                            Carbon::today()
                                        )
                                        ->whereDate(
                                            'employers_authorization_valid_until',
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

            /*
             * Ostali istekli rokovi.
             *
             * Prva pomoć namjerno nije ovdje
             * jer nema rok važenja.
             */
            'certificates_expired' =>
                $query->where(
                    function (
                        Builder $query
                    ): void {
                        $query
                            ->whereHas(
                                'certificates',
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereDate(
                                            'valid_until',
                                            '<',
                                            Carbon::today()
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNull(
                                            'occupational_safety_valid_from'
                                        )
                                        ->whereNotNull(
                                            'employeed_at'
                                        )
                                        ->whereDate(
                                            'employeed_at',
                                            '<',
                                            Carbon::today()
                                                ->subDays(
                                                    60
                                                )
                                        );
                                }
                            )
                            ->orWhere(
                                fn (Builder $q): Builder =>
                                    $q->fireProtectionTrainingExpired()
                            )
                            ->orWhere(
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'toxicology_valid_until'
                                        )
                                        ->whereDate(
                                            'toxicology_valid_until',
                                            '<',
                                            Carbon::today()
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'handling_flammable_materials_valid_until'
                                        )
                                        ->whereDate(
                                            'handling_flammable_materials_valid_until',
                                            '<',
                                            Carbon::today()
                                        );
                                }
                            )
                            ->orWhere(
                                function (
                                    Builder $q
                                ): void {
                                    $q
                                        ->whereNotNull(
                                            'employers_authorization_valid_until'
                                        )
                                        ->whereDate(
                                            'employers_authorization_valid_until',
                                            '<',
                                            Carbon::today()
                                        );
                                }
                            );
                    }
                ),

            default => $query,
        };
    }

    /*
    |--------------------------------------------------------------------------
    | ZNR DOSJE ZAPOSLENIKA
    |--------------------------------------------------------------------------
    */

    /**
     * Zaposlenici dostupni trenutačnom
     * korisniku.
     *
     * Koristimo EmployeeResource query
     * kako bi ostao postojeći owner/tenant
     * scope.
     */
    protected function dossierEmployeeQuery(): Builder
    {
        return EmployeeResource::getEloquentQuery()
            ->whereNull(
                'employees.deleted_at'
            );
    }

    /**
     * Opcije zaposlenika za Select.
     */
    protected function employeeDossierOptions(): array
    {
        return $this
            ->dossierEmployeeQuery()
            ->orderBy(
                'employees.name'
            )
            ->get()
            ->mapWithKeys(
                function (
                    Employee $employee
                ): array {
                    $label =
                        (string)
                        $employee->name;

                    if (
                        filled(
                            $employee->OIB
                        )
                    ) {
                        $label .=
                            ' — OIB: '
                            . $employee->OIB;
                    }

                    return [
                        $employee->getKey()
                            => $label,
                    ];
                }
            )
            ->all();
    }

    /**
     * Dohvat zaposlenika uz postojeći
     * organization / owner scope.
     */
    protected function findDossierEmployee(
        int|string $employeeId
    ): Employee {
        /** @var Employee $employee */
        $employee =
            $this
                ->dossierEmployeeQuery()
                ->whereKey(
                    $employeeId
                )
                ->firstOrFail();

        return $employee;
    }
}