<?php

namespace App\Filament\Pages;

use App\Exports\ActionPlanExport;
use App\Services\ActionPlanService;
use BackedEnum;
use Barryvdh\DomPDF\Facade\Pdf;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;

class ActionPlan extends Page implements HasTable
{
    use InteractsWithTable {
        isTableColumnToggledHidden as protected originalIsTableColumnToggledHidden;
        handleTableFilterUpdates as protected originalHandleTableFilterUpdates;
    }

    protected static string|BackedEnum|null $navigationIcon =
        'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel =
        'Akcijski plan';

    protected static ?string $title =
        'Akcijski plan';

    protected static ?string $slug =
        'akcijski-plan';

    /*
     * Lokacije i Gradilišta imaju navigationSort = 1.
     *
     * Akcijski plan prikazujemo odmah ispod njih,
     * izvan navigacijske grupe Upravljanje.
     */
    protected static ?int $navigationSort = 2;

    protected string $view =
        'filament.pages.action-plan';

    /*
     * Podaci se čuvaju samo tijekom trenutnog
     * zahtjeva, ne u sessionu ili trajnom cacheu.
     */
    protected ?Collection $actionPlanRows = null;

    public static function canAccess(): bool
    {
        return app(
            ActionPlanService::class
        )->canAccess();
    }

    /**
     * Broj otvorenih aktivnosti u navigaciji.
     *
     * Broj se izračunava isključivo iz aktivnosti
     * koje prijavljeni korisnik smije pregledavati.
     */
    public static function getNavigationBadge(): ?string
    {
        if (! static::canAccess()) {
            return null;
        }

        $service = app(
            ActionPlanService::class
        );

        $summary = $service->summary(
            $service->rows()
        );

        return (string) $summary['open'];
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Broj otvorenih aktivnosti';
    }

    public function getMaxContentWidth(): Width|string|null
    {
        return Width::Full;
    }

    /**
     * Primijenjeni filteri privremeno prikazuju pripadajuće kolone,
     * bez promjene korisnikova odabira kolona ili postavki u sessionu.
     */
    protected function getFilterRequiredColumns(): array
    {
        $columns = [];

        foreach (['responsible', 'location', 'priority'] as $name) {
            if (filled(data_get($this->getTableFilterState($name), 'value'))) {
                $columns[] = $name;
            }
        }

        if (filter_var(
            data_get($this->getTableFilterState('mine'), 'isActive', false),
            FILTER_VALIDATE_BOOLEAN
        )) {
            $columns[] = 'assigned_user';
        }

        if (data_get($this->getTableFilterState('status'), 'value') === 'closed') {
            $columns[] = 'completed_at';
        }

        return $columns;
    }

    #[Unexposed]
    public function isTableColumnToggledHidden(string $name): bool
    {
        if (in_array($name, $this->getFilterRequiredColumns(), true)) {
            return false;
        }

        return $this->originalIsTableColumnToggledHidden($name);
    }

    protected function handleTableFilterUpdates(): void
    {
        $this->originalHandleTableFilterUpdates();

        $this->getTable()->flushCachedVisibleColumns();
    }

    /**
     * Ponovna autorizacija svakog učitavanja.
     *
     * Podaci nisu spremljeni u javnim Livewire
     * svojstvima komponente.
     */
    protected function planRows(): Collection
    {
        abort_unless(
            static::canAccess(),
            403
        );

        return $this->actionPlanRows
            ??= app(
                ActionPlanService::class
            )->rows();
    }

    public function getPlanSummary(): array
    {
        return app(
            ActionPlanService::class
        )->summary(
            $this->planRows()
        );
    }

    /**
     * Brzo filtriranje putem gornjih kartica.
     *
     * Brojači prikazuju ukupno stanje aktivnosti,
     * stoga uklanjamo druge aktivne filtre i
     * pretraživanje.
     *
     * Postavka zaključavanja filtera se zadržava.
     */
    public function applySummaryFilter(
        string $summary
    ): void {
        abort_unless(
            static::canAccess(),
            403
        );

        abort_unless(
            in_array(
                $summary,
                [
                    'open',
                    'overdue',
                    'due_soon',
                    'closed',
                ],
                true
            ),
            422
        );

        $locked = filter_var(
            data_get(
                $this->tableFilters,
                'zakljucaj_filtre.isActive',
                false
            ),
            FILTER_VALIDATE_BOOLEAN
        );

        $filters = [
            'source' => [
                'value' => null,
            ],

            'status' => [
                'value' =>
                    $summary === 'closed'
                        ? 'closed'
                        : 'active',
            ],

            'deadline' => [
                'value' =>
                    match ($summary) {
                        'overdue' => 'overdue',
                        'due_soon' => 'due_soon',
                        default => null,
                    },
            ],

            'responsible' => [
                'value' => null,
            ],

            'location' => [
                'value' => null,
            ],

            'priority' => [
                'value' => null,
            ],

            'mine' => [
                'isActive' => false,
            ],

            'zakljucaj_filtre' => [
                'isActive' => $locked,
            ],
        ];

        /*
         * Filament koristi odgođene filtere,
         * koji se potvrđuju kroz applyTableFilters.
         */
        $this->tableDeferredFilters =
            $filters;

        $this->tableSearch = '';

        $this->applyTableFilters();

        $this->resetPage();
    }

    /**
     * Izvoz koristi sve rezultate aktivnih
     * filtera i pretraživanja, bez paginacije.
     */
    protected function exportRows(): Collection
    {
        abort_unless(
            static::canAccess(),
            403
        );

        return $this->filteredRows(
            $this->tableFilters ?? [],
            $this->getTableSearch(),
            $this->getTableSortColumn(),
            $this->getTableSortDirection()
        )->values();
    }

    /**
     * Izvoz akcijskog plana.
     *
     * Oba formata koriste identične podatke,
     * postojeće ovlasti i aktivne filtre.
     */
    protected function getHeaderActions(): array
    {
        return [

            Action::make('export_pdf')
                ->label('Izvoz u PDF')
                ->icon(
                    'heroicon-o-arrow-down-tray'
                )
                ->color('warning')
                ->visible(
                    fn (): bool =>
                        static::canAccess()
                )
                ->action(
                    function () {
                        abort_unless(
                            static::canAccess(),
                            403
                        );

                        $rows =
                            $this->exportRows();

                        $summary = app(
                            ActionPlanService::class
                        )->summary($rows);

                        $pdf = Pdf::loadView(
                            'pdf.action-plan',
                            [
                                'rows' => $rows,

                                'summary' => $summary,

                                'generatedAt' =>
                                    now('Europe/Zagreb')
                                        ->format(
                                            'd.m.Y. H:i'
                                        ),
                            ]
                        )
                            ->setPaper(
                                'a4',
                                'landscape'
                            )
                            ->setOptions([
                                'isHtml5ParserEnabled' => true,
                                'isRemoteEnabled' => false,
                                'isPhpEnabled' => false,
                                'defaultFont' => 'DejaVu Sans',
                                'dpi' => 96,
                            ]);

                        return response()->streamDownload(
                            function () use ($pdf): void {
                                echo $pdf->output();
                            },
                            'akcijski-plan-'
                                . now('Europe/Zagreb')
                                    ->format('Y-m-d')
                                . '.pdf'
                        );
                    }
                ),

            Action::make('export_excel')
                ->label('Izvoz u Excel')
                ->icon(
                    'heroicon-o-document-arrow-down'
                )
                ->color('success')
                ->visible(
                    fn (): bool =>
                        static::canAccess()
                )
                ->action(
                    function () {
                        abort_unless(
                            static::canAccess(),
                            403
                        );

                        return Excel::download(
                            new ActionPlanExport(
                                $this->exportRows()
                            ),
                            'akcijski-plan-'
                                . now('Europe/Zagreb')
                                    ->format('Y-m-d')
                                . '.xlsx'
                        );
                    }
                ),
        ];
    }

    /**
     * Dostupne opcije filtera nastaju isključivo
     * iz zapisa koje korisnik smije pregledavati.
     */
    protected function filterOptions(
        string $column
    ): array {
        return $this->planRows()
            ->pluck($column)
            ->filter(
                fn ($value): bool =>
                    filled($value)
            )
            ->unique()
            ->sort(
                SORT_NATURAL
                    | SORT_FLAG_CASE
            )
            ->mapWithKeys(
                fn ($value): array => [
                    (string) $value =>
                        (string) $value,
                ]
            )
            ->all();
    }

    protected function sourceOptions(): array
    {
        $available = $this->planRows()
            ->pluck('source_keys')
            ->flatten()
            ->unique()
            ->all();

        return array_intersect_key(
            ActionPlanService::SOURCES,
            array_flip($available)
        );
    }

    public function table(Table $table): Table
    {
        return $table

            /*
             * Koristimo objedinjene podatke
             * iz ActionPlanService servisa.
             *
             * Laravel modeli ostaju u svojim
             * izvornim modulima.
             */
            ->records(
                function (
                    array $filters,
                    ?string $search,
                    ?string $sortColumn,
                    ?string $sortDirection,
                    int $page,
                    int $recordsPerPage
                ): LengthAwarePaginator {
                    $rows =
                        $this->filteredRows(
                            $filters,
                            $search,
                            $sortColumn,
                            $sortDirection
                        );

                    return new LengthAwarePaginator(
                        items: $rows->forPage(
                            $page,
                            $recordsPerPage
                        ),
                        total: $rows->count(),
                        perPage: $recordsPerPage,
                        currentPage: $page
                    );
                }
            )

            ->columns([

                TextColumn::make('organization')
                    ->label('Organizacija')
                    ->visible(
                        fn (): bool =>
                            auth()->user()?->isSuperAdmin()
                                === true
                    )
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('source')
                    ->label('Izvor')
                    ->badge()
                    ->color('gray')
                    ->description(
                        fn (array $record): ?string =>
                            $record['source_reference']
                    )
                    ->searchable()
                    ->sortable()
                    ->wrap(),

                TextColumn::make('activity')
                    ->label('Aktivnost / mjera')
                    ->description(
                        fn (array $record): ?string =>
                            filled($record['description'])
                                ? str(
                                    $record['description']
                                )->limit(100)->toString()
                                : null
                    )
                    ->tooltip(
                        fn (array $record): ?string =>
                            filled($record['description'])
                                ? $record['description']
                                : $record['activity']
                    )
                    ->limit(160)
                    ->weight('medium')
                    ->searchable()
                    ->wrap(),

                TextColumn::make('location')
                    ->label('Lokacija / Gradilište')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('responsible')
                    ->label('Odgovorna osoba')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->toggleable(),

                TextColumn::make('assigned_user')
                    ->label('Dodijeljeni korisnik')
                    ->placeholder('—')
                    ->searchable()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                TextColumn::make('priority')
                    ->label('Prioritet')
                    ->badge()
                    ->placeholder('—')
                    ->formatStateUsing(
                        fn (?string $state): ?string =>
                            match ($state) {
                                'low' => 'Nizak',
                                'medium' => 'Srednji',
                                'high' => 'Visok',
                                'critical' => 'Kritičan',
                                default => $state,
                            }
                    )
                    ->color(
                        fn (?string $state): string =>
                            match ($state) {
                                'low' => 'gray',
                                'medium' => 'info',
                                'high' => 'warning',
                                'critical' => 'danger',
                                default => 'gray',
                            }
                    )
                    ->toggleable(),

                TextColumn::make('due_date')
                    ->label('Rok')
                    ->badge()
                    ->placeholder('Bez roka')
                    ->formatStateUsing(
                        fn (?string $state): ?string =>
                            filled($state)
                                ? Carbon::parse(
                                    $state
                                )->format('d.m.Y.')
                                : null
                    )
                    ->color(
                        fn (array $record): string =>
                            match ($record['deadline']) {
                                'overdue' => 'danger',
                                'due_soon' => 'warning',
                                'valid' => 'success',
                                'closed' => 'success',
                                default => 'gray',
                            }
                    )
                    ->icon(
                        fn (array $record): ?string =>
                            match ($record['deadline']) {
                                'overdue' =>
                                    'heroicon-o-x-circle',

                                'due_soon' =>
                                    'heroicon-o-clock',

                                'valid', 'closed' =>
                                    'heroicon-o-check-circle',

                                default =>
                                    null,
                            }
                    )
                    ->sortable(),

                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->formatStateUsing(
                        fn (string $state): string =>
                            ActionPlanService::STATUSES[
                                $state
                            ] ?? $state
                    )
                    ->color(
                        fn (string $state): string =>
                            match ($state) {
                                'open' => 'gray',
                                'in_progress' => 'warning',
                                'closed' => 'success',
                                'transferred' => 'info',
                                default => 'gray',
                            }
                    )
                    ->sortable(),

                TextColumn::make('completed_at')
                    ->label('Datum završetka')
                    ->placeholder('—')
                    ->formatStateUsing(
                        fn (?string $state): ?string =>
                            filled($state)
                                ? Carbon::parse(
                                    $state
                                )->format('d.m.Y.')
                                : null
                    )
                    ->sortable()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),
            ])

            ->filters([

                SelectFilter::make('source')
                    ->label('Izvor aktivnosti')
                    ->options(
                        fn (): array =>
                            $this->sourceOptions()
                    ),

                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'active' => 'Sve otvorene aktivnosti',

                        ...ActionPlanService::STATUSES,
                    ])
                    ->default('active'),

                SelectFilter::make('deadline')
                    ->label('Rok')
                    ->options([
                        'overdue' => 'Rok istekao',
                        'due_soon' => 'Istječe unutar 30 dana',
                        'valid' => 'Više od 30 dana',
                        'no_date' => 'Bez definiranog roka',
                    ]),

                SelectFilter::make('responsible')
                    ->label('Odgovorna osoba')
                    ->options(
                        fn (): array =>
                            $this->filterOptions(
                                'responsible'
                            )
                    )
                    ->searchable(),

                SelectFilter::make('location')
                    ->label('Lokacija / Gradilište')
                    ->options(
                        fn (): array =>
                            $this->filterOptions(
                                'location'
                            )
                    )
                    ->searchable(),

                SelectFilter::make('priority')
                    ->label('Prioritet')
                    ->options([
                        'low' => 'Nizak',
                        'medium' => 'Srednji',
                        'high' => 'Visok',
                        'critical' => 'Kritičan',
                    ]),

                Filter::make('mine')
                    ->label('Moje aktivnosti'),

                /*
                 * Zaključavanje filtera.
                 *
                 * Isti princip kao u ostalim
                 * modulima ZNR LIDER aplikacije.
                 */
                Filter::make('zakljucaj_filtre')
                    ->label('Zaključaj filtre')
                    ->indicator('Filtri zaključani'),
            ])

            ->persistFiltersInSession(
                function (HasTable $livewire): bool {
                    if (
                        request()->isMethod('GET')
                        && request()->hasAny([
                            'pregled',
                            'filters',
                            'tableFilters',
                        ])
                    ) {
                        return false;
                    }

                    $stateKey =
                        'zakljucaj_filtre.isActive';

                    $checked = data_get(
                        $livewire->tableFilters,
                        $stateKey,
                        false
                    );

                    $wasChecked = session()->get(
                        $livewire->getTableFiltersSessionKey()
                            . '.'
                            . $stateKey,
                        false
                    );

                    return filter_var(
                        $checked,
                        FILTER_VALIDATE_BOOLEAN
                    )
                        || filter_var(
                            $wasChecked,
                            FILTER_VALIDATE_BOOLEAN
                        );
                }
            )

            ->recordActions([

                Action::make('open_source')
                    ->label(
                        fn (array $record): string =>
                            $record['url_label']
                    )
                    ->icon(
                        'heroicon-o-arrow-top-right-on-square'
                    )
                    ->color('warning')
                    ->url(
                        fn (array $record): ?string =>
                            $record['url']
                    )
                    ->visible(
                        fn (array $record): bool =>
                            filled($record['url'])
                    ),
            ])

            ->paginated([
                10,
                25,
                50,
                100,
            ])

            ->defaultPaginationPageOption(25)

            ->emptyStateHeading(
                'Nema aktivnosti za odabrane kriterije'
            )

            ->emptyStateDescription(
                'Promijenite filtre ili pretraživanje za prikaz drugih aktivnosti.'
            )

            ->emptyStateIcon(
                'heroicon-o-clipboard-document-check'
            );
    }

    /**
     * Filtriranje korisniku već dostupnih zapisa.
     *
     * Filter nikada ne može proširiti tenant
     * scope niti omogućiti pristup tuđim podacima.
     */
    protected function filteredRows(
        array $filters,
        ?string $search,
        ?string $sortColumn,
        ?string $sortDirection
    ): Collection {
        $rows = $this->planRows();

        $source =
            $filters['source']['value'] ?? null;

        if (filled($source)) {
            $rows = $rows->filter(
                fn (array $row): bool =>
                    in_array(
                        $source,
                        $row['source_keys'],
                        true
                    )
            );
        }

        $status =
            $filters['status']['value'] ?? null;

        if ($status === 'active') {
            $rows = $rows->filter(
                fn (array $row): bool =>
                    in_array(
                        $row['status'],
                        [
                            'open',
                            'in_progress',
                        ],
                        true
                    )
            );
        } elseif (filled($status)) {
            $rows = $rows->where(
                'status',
                $status
            );
        }

        foreach (
            [
                'deadline',
                'responsible',
                'location',
                'priority',
            ] as $column
        ) {
            $value =
                $filters[$column]['value']
                    ?? null;

            if (filled($value)) {
                $rows = $rows->where(
                    $column,
                    $value
                );
            }
        }

        if (
            $filters['mine']['isActive']
                ?? false
        ) {
            $rows = $rows->where(
                'mine',
                true
            );
        }

        if (filled($search)) {
            $search = mb_strtolower(
                trim($search)
            );

            $rows = $rows->filter(
                function (array $row) use (
                    $search
                ): bool {
                    $haystack = mb_strtolower(
                        implode(' ', [
                            $row['organization'],
                            $row['source'],
                            $row['source_reference'],
                            $row['activity'],
                            $row['description'],
                            $row['location'],
                            $row['responsible'],
                            $row['assigned_user'],
                        ])
                    );

                    return str_contains(
                        $haystack,
                        $search
                    );
                }
            );
        }

        /*
         * Ručno sortiranje prema odabranom
         * stupcu Filament tablice.
         */
        $allowedSortColumns = [
            'organization',
            'source',
            'location',
            'responsible',
            'due_date',
            'status',
            'completed_at',
        ];

        if (
            $sortColumn
            && in_array(
                $sortColumn,
                $allowedSortColumns,
                true
            )
        ) {
            return $rows->sortBy(
                $sortColumn,
                SORT_NATURAL
                    | SORT_FLAG_CASE,
                $sortDirection === 'desc'
            );
        }

        /*
         * Zadani redoslijed:
         *
         * 1. Istekli rokovi
         * 2. Uskoro istječe
         * 3. Važeći rokovi
         * 4. Aktivnosti bez roka
         * 5. Zatvorene aktivnosti
         * 6. Preneseni nalazi
         */
        return $rows->sortBy([
            fn (array $a, array $b): int =>
                $this->deadlineOrder(
                    $a['deadline']
                )
                <=>
                $this->deadlineOrder(
                    $b['deadline']
                ),

            fn (array $a, array $b): int =>
                strcmp(
                    $a['due_date'] ?? '9999-12-31',
                    $b['due_date'] ?? '9999-12-31'
                ),

            fn (array $a, array $b): int =>
                strcmp(
                    $a['id'],
                    $b['id']
                ),
        ]);
    }

    protected function deadlineOrder(
        string $deadline
    ): int {
        return match ($deadline) {
            'overdue' => 1,
            'due_soon' => 2,
            'valid' => 3,
            'no_date' => 4,
            'closed' => 5,
            'transferred' => 6,
            default => 7,
        };
    }
}