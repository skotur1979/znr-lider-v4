<?php

namespace App\Services;

use App\Filament\Resources\Employees\EmployeeResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Illuminate\Database\Eloquent\SoftDeletes;

class WorkLocationReportService
{
    /*
    |--------------------------------------------------------------------------
    | Statusi rokova
    |--------------------------------------------------------------------------
    */

    private const DEADLINE_LABELS = [
        'danger' => 'Isteklo',
        'warning' => 'Uskoro istječe',
        'success' => 'Važeće',
        'gray' => 'Nema evidentiranog roka',
    ];

    /*
    |--------------------------------------------------------------------------
    | Razlozi zakljucivanja dodjela
    |--------------------------------------------------------------------------
    */

    private const END_REASON_LABELS = [
        'released' => 'Razduživanje',
        'transfer' => 'Premještanje',
        'location_completed' => 'Završetak lokacije',
        'location_deactivated' => 'Deaktiviranje lokacije',
        'location_archived' => 'Arhiviranje lokacije',
        'location_deleted' => 'Brisanje lokacije',
        'resource_deleted' => 'Brisanje matičnog zapisa',
    ];

    /*
    |--------------------------------------------------------------------------
    | Priprema zajednickih podataka izvjestaja
    |--------------------------------------------------------------------------
    */

    public function build(
        WorkLocation $location,
        bool $includeHistory = false
    ): array {

        abort_unless(
            WorkLocationResource::canView($location),
            403
        );

        /*
         * Ponovno ucitavamo zapis kroz
         * autorizirani Resource query.
         */

        $location = WorkLocationResource::getEloquentQuery()
            ->whereKey($location->getKey())
            ->where(
                'user_id',
                $location->user_id
            )
            ->firstOrFail();

        abort_unless(
            WorkLocationResource::canView($location),
            403
        );

        /*
         * Koristimo postojecu statistiku,
         * uz dodatne pojedinacne resurse.
         */

        $statistics = app(
            WorkLocationStatisticsService::class
        )->calculate(
            $location,
            true
        );

        $generatedAt = now();

        $organization =
            $location->user?->organization_name
            ?: $location->user?->name
            ?: '-';

        $sections = [];

        /*
         * Osnovni podaci lokacije.
         */

        $sections[] = $this->section(
            'Sažetak',
            ['Podatak', 'Vrijednost'],
            $this->locationDetails(
                $location,
                $organization,
                $generatedAt
            ),
            [30, 65]
        );

        /*
         * Zbirni pregled resursa i rokova.
         */

        $summaryRows = [];

        $totalResources = 0;

        foreach ($statistics['rows'] as $module) {

            $totalResources +=
                $module['count'];

            $summaryRows[] = [

                $module['label'],

                $module['count'],

                $module['has_deadlines']
                    ? $module['counts']['danger']
                    : '-',

                $module['has_deadlines']
                    ? $module['counts']['warning']
                    : '-',

                $module['has_deadlines']
                    ? $module['counts']['success']
                    : '-',
            ];
        }

        $summaryRows[] = [

            'UKUPNO',

            $totalResources,

            $statistics['totals']['danger'],

            $statistics['totals']['warning'],

            $statistics['totals']['success'],
        ];

        $sections[] = $this->section(
            'Pregled rokova',
            [
                'Modul',
                'Broj resursa',
                'Isteklo',
                'Uskoro istječe',
                'Važeće',
            ],
            $summaryRows,
            [30, 17, 15, 20, 15]
        );

        /*
         * Detaljni pregled svih modula
         * za koje korisnik ima pravo pregleda.
         */

        foreach ($statistics['rows'] as $module) {

            $resourceRows = [];

            $resources = collect(
                $module['resources'] ?? []
            )
                ->sortBy(
                    'name',
                    SORT_NATURAL | SORT_FLAG_CASE
                )
                ->values();

            foreach ($resources as $index => $resource) {

                $deadlines = collect(
                    $resource['deadlines']
                )
                    ->sortBy('date_key')
                    ->values();

                if ($deadlines->isEmpty()) {

                    $resourceRows[] = [

                        $index + 1,

                        $resource['name'],

                        '-',

                        '-',

                        $module['has_deadlines']
                            ? 'Nema evidentiranog roka'
                            : 'Nije primjenjivo',
                    ];

                    continue;
                }

                foreach ($deadlines as $deadline) {

                    $resourceRows[] = [

                        $index + 1,

                        $resource['name'],

                        $deadline['label'],

                        $deadline['date'],

                        self::DEADLINE_LABELS[
                            $deadline['color']
                        ] ?? '-',
                    ];
                }
            }

            $sections[] = $this->section(
                $module['label'],
                [
                    'R.br.',
                    'Naziv resursa',
                    'Vrsta roka',
                    'Vrijedi do',
                    'Status roka',
                ],
                $resourceRows,
                [8, 48, 36, 17, 27],
                [
                    4 => 'd.m.Y.',
                ],
                5
            );
        }
        /*
         * Sigurnosne aktivnosti povezane s lokacijom.
         *
         * Ne uključujemo ih u broj dodijeljenih
         * resursa niti u statistiku njihovih rokova.
         */

        $sections = array_merge(
            $sections,
            $this->activitySections($location)
        );

        /*
         * Povijest je opcionalna i sadrzi
         * samo zakljucene dodjele.
         */

        if ($includeHistory) {

            $sections[] = $this->section(
                'Povijest dodjela',
                [
                    'Modul',
                    'Naziv resursa',
                    'Dodijeljeno',
                    'Razduženo',
                    'Razlog razduživanja',
                ],
                $this->historyRows(
                    $location,
                    $statistics['rows']
                ),
                [25, 45, 24, 24, 35],
                [
                    3 => 'd.m.Y. H:i',
                    4 => 'd.m.Y. H:i',
                ]
            );
        }

        return [

            'title' =>
                'Izvještaj o stanju lokacije i gradilišta',

            'location_id' =>
                $location->getKey(),

            'location_name' =>
                $location->name,

            'organization' =>
                $organization,

            'generated_at' =>
                $generatedAt->format('d.m.Y. H:i'),

            'include_history' =>
                $includeHistory,

            'totals' =>
                $statistics['totals'],

            'total_resources' =>
                $totalResources,

            'sections' =>
                $sections,
        ];
    }
    /*
    |--------------------------------------------------------------------------
    | Sigurnosne aktivnosti lokacije
    |--------------------------------------------------------------------------
    */

    protected function activitySections(
        WorkLocation $location
    ): array {

        $service = app(
            WorkLocationActivitySummaryService::class
        );

        $summaryRows = [];

        $sections = [];

        /*
         * Zapažanja
         */

        $observations = $service->observations(
            $location,
            true
        );

        if ($observations !== null) {

            $summaryRows[] = [

                'Zapažanja',

                $observations['total'],

                sprintf(
                    '%d nije započeto; %d u tijeku; %d završeno',
                    $observations['not_started'],
                    $observations['in_progress'],
                    $observations['completed']
                ),
            ];

            $sections[] = $this->section(

                'Zapažanja',

                [
                    'Datum',
                    'Vrsta zapažanja',
                    'Prioritet',
                    'Opis (sažetak)',
                    'Odgovorna osoba',
                    'Rok',
                    'Status',
                ],

                $observations['rows'],

                [16, 25, 16, 55, 25, 16, 20],

                [
                    1 => 'd.m.Y.',
                    6 => 'd.m.Y.',
                ]
            );
        }

        /*
         * Nadzori i 5S
         */

        $inspections = $service->inspections(
            $location,
            true
        );

        if ($inspections !== null) {

            $summaryRows[] = [

                'Nadzori i 5S',

                $inspections['total'],

                sprintf(
                    '%d nadzora; %d 5S nadzora',
                    $inspections['general'],
                    $inspections['five_s']
                ),
            ];

            $sections[] = $this->section(

                'Nadzori i 5S',

                [
                    'Broj nadzora',
                    'Datum',
                    'Naziv nadzora',
                    'Vrsta',
                    'Broj nalaza',
                    '5S rezultat',
                ],

                $inspections['rows'],

                [20, 16, 55, 20, 16, 16],

                [
                    2 => 'd.m.Y.',
                ]
            );
        }

        /*
         * Dozvole za rad
         */

        $workPermits = $service->workPermits(
            $location,
            true
        );

        if ($workPermits !== null) {

            $summaryRows[] = [

                'Dozvole za rad',

                $workPermits['total'],

                sprintf(
                    '%d vremenski važećih; %d isteklih; '
                    . '%d završenih; %d čeka početak / nastavak; '
                    . '%d s nepotpunim datumima',
                    $workPermits['valid'],
                    $workPermits['expired'],
                    $workPermits['completed'],
                    $workPermits['pending'],
                    $workPermits['undefined']
                ),
            ];

            $sections[] = $this->section(

                'Dozvole za rad',

                [
                    'Broj dozvole',
                    'Opis radova (sažetak)',
                    'Vrijedi od',
                    'Vrijedi do',
                    'Produženje od',
                    'Produženje do',
                    'Vremensko stanje / završetak',
                ],

                $workPermits['rows'],

                [19, 45, 23, 23, 23, 23, 32],

                [
                    3 => 'd.m.Y. H:i',
                    4 => 'd.m.Y. H:i',
                    5 => 'd.m.Y. H:i',
                    6 => 'd.m.Y. H:i',
                ]
            );
        }

        /*
         * Incidenti i ozljede
         */

        $incidents = $service->incidents(
            $location,
            true
        );

        if ($incidents !== null) {

            $summaryRows[] = [

                'Incidenti – ozljede',

                $incidents['total'],

                sprintf(
                    '%d LTA; %d MTA; %d FAA; '
                    . '%d izgubljenih radnih dana',
                    $incidents['lta'],
                    $incidents['mta'],
                    $incidents['faa'],
                    $incidents['lost_days']
                ),
            ];

            $sections[] = $this->section(

                'Incidenti – ozljede',

                [
                    'Datum nastanka',
                    'Vrsta incidenta',
                    'Mjesto nastanka',
                    'Izgubljeni radni dani',
                ],

                $incidents['rows'],

                [20, 22, 65, 26],

                [
                    1 => 'd.m.Y.',
                ]
            );
        }

        /*
         * Ako korisnik nema pristup nijednom
         * sigurnosnom modulu, ne prikazujemo
         * ni zbirnu sekciju aktivnosti.
         */

        if (empty($summaryRows)) {
            return [];
        }

        /*
         * Sažetak postavljamo ispred detaljnih
         * evidencija sigurnosnih aktivnosti.
         */

        $summary = $this->section(

            'Sigurnost i aktivnosti',

            [
                'Modul',
                'Ukupno – sve godine',
                'Stanje aktivnosti',
            ],

            $summaryRows,

            [30, 25, 100]
        );

        return array_merge(
            [$summary],
            $sections
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Osnovni podaci lokacije
    |--------------------------------------------------------------------------
    */

    protected function locationDetails(
        WorkLocation $location,
        string $organization,
        \DateTimeInterface $generatedAt
    ): array {

        $status = $location->isArchived()
            ? 'Arhivirana'
            : (
                WorkLocation::statusOptions()[
                    $location->status
                ] ?? '-'
            );

        $rows = [

            ['Organizacija', $organization],

            ['Naziv lokacije', $location->name],

            ['Oznaka lokacije', $location->code ?: '-'],

            [
                'Vrsta lokacije',
                WorkLocation::typeOptions()[
                    $location->type
                ] ?? '-',
            ],

            ['Status', $status],

            ['Adresa', $location->address ?: '-'],

            ['Poštanski broj', $location->postal_code ?: '-'],

            ['Mjesto', $location->city ?: '-'],

            ['Država', $location->country ?: '-'],

            ['Naručitelj', $location->client ?: '-'],

            ['Broj projekta', $location->project_number ?: '-'],
        ];

        /*
         * Kontakt odgovorne osobe ne izvozimo
         * korisnicima bez odgovarajuceg
         * prava pregleda zaposlenika.
         */

        $canViewResponsible =
            EmployeeResource::canViewAny();

        if (
            $canViewResponsible
            && $location->responsible_employee_id
        ) {

            $employee = EmployeeResource::getEloquentQuery()
                ->withTrashed()
                ->where(
                    'employees.user_id',
                    $location->user_id
                )
                ->whereKey(
                    $location->responsible_employee_id
                )
                ->first();

            $canViewResponsible =
                $employee !== null
                && EmployeeResource::canView($employee);
        }

        if ($canViewResponsible) {

            $rows[] = [
                'Odgovorna osoba',
                $location->responsible_name ?: '-',
            ];

            $rows[] = [
                'Funkcija odgovorne osobe',
                $location->responsible_position ?: '-',
            ];

            $rows[] = [
                'Telefon',
                $location->responsible_phone ?: '-',
            ];

            $rows[] = [
                'E-mail',
                $location->responsible_email ?: '-',
            ];
        }

        $rows[] = [
            'Datum početka',
            $location->start_date?->format('d.m.Y.') ?? '-',
        ];

        $rows[] = [
            'Planirani završetak',
            $location->planned_end_date?->format('d.m.Y.') ?? '-',
        ];

        $rows[] = [
            'Stvarni završetak',
            $location->actual_end_date?->format('d.m.Y.') ?? '-',
        ];

        $rows[] = [
            'Datum arhiviranja',
            $location->archived_at?->format('d.m.Y. H:i') ?? '-',
        ];

        $rows[] = [
            'Datum izrade izvještaja',
            $generatedAt->format('d.m.Y. H:i'),
        ];

        return $rows;
    }

    /*
    |--------------------------------------------------------------------------
    | Povijest dodjela
    |--------------------------------------------------------------------------
    */

    protected function historyRows(
        WorkLocation $location,
        array $modules
    ): array {

        $service = app(
            WorkLocationAssignmentService::class
        );

        $history = [];

        foreach ($modules as $module) {

            $definition =
                $service->definition(
                    $module['type']
                );

            $assignmentClass =
                $definition['assignment'];

            $resourceClass =
                $definition['resource'];

            $modelClass =
                $definition['model'];

            $foreignKey =
                $definition['foreign_key'];

            $snapshotKey =
                $definition['snapshot_key'];

            $nameKey =
                $definition['name_key'];

            if (! $resourceClass::canViewAny()) {
                continue;
            }

            $assignments = $assignmentClass::query()
                ->where(
                    'work_location_id',
                    $location->getKey()
                )
                ->ended()
                ->orderByDesc('ended_at')
                ->get();

            if ($assignments->isEmpty()) {
                continue;
            }

            /*
             * Za postojece maticne zapise
             * ponovno provjeravamo vlasnistvo
             * i korisnicke ovlasti.
             */

            $resourceIds = $assignments
                ->pluck($foreignKey)
                ->filter()
                ->unique()
                ->values();

            $allowedResources = collect();

            if ($resourceIds->isNotEmpty()) {

                $table =
                    (new $modelClass())->getTable();

                $query =
                    $resourceClass::getEloquentQuery();

                if (
                    in_array(
                        SoftDeletes::class,
                        class_uses_recursive($modelClass),
                        true
                    )
                ) {
                    $query->withTrashed();
                }

                $allowedResources = $query
                    ->where(
                        $table . '.user_id',
                        $location->user_id
                    )
                    ->whereIn(
                        $table . '.id',
                        $resourceIds
                    )
                    ->get()
                    ->filter(
                        fn ($record): bool =>
                            $resourceClass::canView($record)
                    )
                    ->keyBy(
                        fn ($record) =>
                            $record->getKey()
                    );
            }

            foreach ($assignments as $assignment) {

                $resourceId =
                    $assignment->{$foreignKey};

                $snapshotId =
                    $assignment->{$snapshotKey};

                /*
                 * Ako maticni zapis postoji,
                 * mora biti dostupan korisniku.
                 *
                 * Ako je fizicki obrisan,
                 * koristimo sacuvani povijesni naziv.
                 */

                if ($resourceId !== null) {

                    if (
                        (int) $resourceId !== (int) $snapshotId
                        || ! $allowedResources->has($resourceId)
                    ) {
                        continue;
                    }
                }

                if (
                    (int) $snapshotId <= 0
                    || blank($assignment->{$nameKey})
                ) {
                    continue;
                }

                $history[] = [

                    'module' =>
                        $module['label'],

                    'name' =>
                        $assignment->{$nameKey},

                    'assigned_at' =>
                        $assignment->assigned_at
                            ?->format('d.m.Y. H:i') ?? '-',

                    'ended_at' =>
                        $assignment->ended_at
                            ?->format('d.m.Y. H:i') ?? '-',

                    'sort_key' =>
                        $assignment->ended_at
                            ?->format('Y-m-d H:i:s') ?? '',

                    'reason' =>
                        self::END_REASON_LABELS[
                            $assignment->end_reason
                        ] ?? '-',
                ];
            }
        }

        return collect($history)
            ->sortByDesc('sort_key')
            ->map(
                fn (array $row): array => [

                    $row['module'],

                    $row['name'],

                    $row['assigned_at'],

                    $row['ended_at'],

                    $row['reason'],
                ]
            )
            ->values()
            ->all();
    }

    /*
    |--------------------------------------------------------------------------
    | Zajednicka struktura tablica
    |--------------------------------------------------------------------------
    */

    protected function section(
        string $title,
        array $headings,
        array $rows,
        array $widths,
        array $dateFormats = [],
        ?int $statusColumn = null
    ): array {

        return [

            'title' => $title,

            'headings' => $headings,

            'rows' => $rows,

            'widths' => $widths,

            'date_formats' => $dateFormats,

            'status_column' => $statusColumn,
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Boje statusa u izvjestajima
    |--------------------------------------------------------------------------
    */

    public static function statusColors(
        string $status
    ): array {

        return match ($status) {

            'Isteklo' => [
                'background' => 'FF0000',
                'text' => 'FFFFFF',
            ],

            'Uskoro istječe' => [
                'background' => 'FFFF00',
                'text' => '000000',
            ],

            'Važeće' => [
                'background' => 'FFFFFF',
                'text' => '000000',
            ],

            default => [
                'background' => 'FFFFFF',
                'text' => '000000',
            ],
        };
    }
}