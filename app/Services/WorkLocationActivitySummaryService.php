<?php

namespace App\Services;

use App\Filament\Resources\Incidents\IncidentResource;
use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\Observations\ObservationResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Filament\Resources\WorkPermits\WorkPermitResource;
use App\Models\Incident;
use App\Models\Inspection;
use App\Models\Observation;
use App\Models\WorkLocation;
use App\Models\WorkPermit;
use Illuminate\Support\Str;

class WorkLocationActivitySummaryService
{
    public function canViewActivities(
        WorkLocation $location
    ): bool {
        return $this->canViewObservations($location)
            || $this->canViewInspections($location)
            || $this->canViewWorkPermits($location)
            || $this->canViewIncidents($location);
    }

    public function canViewIncidents(
        WorkLocation $location
    ): bool {
        return WorkLocationResource::canView($location)
            && IncidentResource::canViewAny();
    }

    public function canViewWorkPermits(
        WorkLocation $location
    ): bool {
        return WorkLocationResource::canView($location)
            && WorkPermitResource::canViewAny();
    }

    public function canViewInspections(
        WorkLocation $location
    ): bool {
        return WorkLocationResource::canView($location)
            && InspectionResource::canViewAny();
    }

    public function canViewObservations(
        WorkLocation $location
    ): bool {
        return WorkLocationResource::canView($location)
            && ObservationResource::canViewAny();
    }

    public function incidents(
        WorkLocation $location,
        bool $includeDetails = false
    ): ?array {

        if (! $this->canViewIncidents($location)) {
            return null;
        }

        /*
         * Koristimo postojeću centralnu
         * evidenciju incidenata.
         */

        $records = IncidentResource::getEloquentQuery()
            ->withoutTrashed()
            ->where(
                'incidents.user_id',
                $location->user_id
            )
            ->where(
                'incidents.work_location_id',
                $location->getKey()
            )
            ->get()
            ->filter(
                fn (Incident $record): bool =>
                    IncidentResource::canView($record)
            );

        $types = $records->countBy(
            'type_of_incident'
        );

        /*
         * Izgubljeni radni dani odnose se
         * isključivo na LTA incidente.
         */

        $lostDays = (int) $records
            ->where('type_of_incident', 'LTA')
            ->sum(
                fn (Incident $record): int =>
                    (int) ($record->working_days_lost ?? 0)
            );

        $user = auth()->user();

        $canCreate =
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId()
                === (int) $location->user_id
            && $location->isAvailableForAssignments()
            && IncidentResource::canCreate();

        return [
            'total' => $records->count(),

            'lta' =>
                (int) $types->get('LTA', 0),

            'mta' =>
                (int) $types->get('MTA', 0),

            'faa' =>
                (int) $types->get('FAA', 0),

            'lost_days' =>
                $lostDays,

            ...($includeDetails ? [
                'rows' => $records
                    ->sortByDesc('date_occurred')
                    ->map(
                        fn (Incident $record): array => [

                            $record->date_occurred
                                ?->format('d.m.Y.') ?? '-',

                            $record->type_of_incident ?: '-',

                            $record->location ?: '-',

                            $record->type_of_incident === 'LTA'
                            && $record->working_days_lost !== null
                                ? (int) $record->working_days_lost
                                : '-',
                        ]
                    )
                    ->values()
                    ->all(),
            ] : []),

            'view_url' =>
                IncidentResource::getUrl(
                    'index',
                    [
                        'filters' => [
                            'work_location_id' => [
                                'value' =>
                                    (string) $location->getKey(),
                            ],

                            'status' => [
                                'value' => 'active',
                            ],

                            'godina_filter' => [
                                'value' => 'all',
                            ],
                        ],
                    ]
                ),

            'create_url' =>
                $canCreate
                    ? IncidentResource::getUrl(
                        'create',
                        [
                            'work_location_id' =>
                                $location->getKey(),
                        ]
                    )
                    : null,
        ];
    }

    public function workPermits(
        WorkLocation $location,
        bool $includeDetails = false
    ): ?array {
        if (! $this->canViewWorkPermits($location)) {
            return null;
        }

        /*
         * Podatke čitamo iz postojeće centralne
         * evidencije dozvola za rad.
         */

        $records = WorkPermitResource::getEloquentQuery()
            ->withoutTrashed()
            ->where(
                'work_permits.user_id',
                $location->user_id
            )
            ->where(
                'work_permits.work_location_id',
                $location->getKey()
            )
            ->get()
            ->filter(
                fn (WorkPermit $record): bool =>
                    WorkPermitResource::canView($record)
            );

        $counts = [
            'valid' => 0,
            'expired' => 0,
            'completed' => 0,
            'pending' => 0,
            'undefined' => 0,
        ];

        $now = now();

        $permitStatuses = [];

        foreach ($records as $record) {

            /*
             * Evidentirani završetak radova
             * ima prednost nad datumima valjanosti.
             */

            if ($record->works_finished === true) {

                $counts['completed']++;

                if ($includeDetails) {
                    $permitStatuses[$record->getKey()] =
                        'Završeni radovi';
                }

                continue;
            }

            /*
             * Izvorna dozvola i produženje promatraju
             * se kao dva zasebna vremenska intervala.
             *
             * Ne pretpostavljamo da je razdoblje
             * između njih automatski pokriveno.
             */

            $intervals = [
                [
                    $record->valid_from,
                    $record->valid_until,
                ],
            ];

            if (
                $record->extension_valid_from !== null
                || $record->extension_valid_until !== null
            ) {
                $intervals[] = [
                    $record->extension_valid_from,
                    $record->extension_valid_until,
                ];
            }

            $isValid = false;
            $hasFutureInterval = false;
            $hasIncompleteInterval = false;

            foreach ($intervals as [$from, $until]) {

                if (
                    $from === null
                    || $until === null
                    || $until->lt($from)
                ) {
                    $hasIncompleteInterval = true;

                    continue;
                }

                if (
                    $now->gte($from)
                    && $now->lte($until)
                ) {
                    $isValid = true;

                    break;
                }

                if ($now->lt($from)) {

                    $hasFutureInterval = true;
                }
            }

            if ($isValid) {

                $counts['valid']++;

                $statusLabel = 'Vremenski važeća';

            } elseif ($hasIncompleteInterval) {

                $counts['undefined']++;

                $statusLabel = 'Nepotpuni datumi';

            } elseif ($hasFutureInterval) {

                $counts['pending']++;

                $statusLabel = 'Čeka početak / nastavak';

            } else {

                $counts['expired']++;

                $statusLabel = 'Istekla';
            }

            if ($includeDetails) {
                $permitStatuses[$record->getKey()] =
                    $statusLabel;
            }
        }

        $user = auth()->user();

        $canCreate =
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId()
                === (int) $location->user_id
            && $location->isAvailableForAssignments()
            && WorkPermitResource::canCreate();

        return [
            'total' => $records->count(),

            'valid' => $counts['valid'],

            'expired' => $counts['expired'],

            'completed' => $counts['completed'],

            'pending' => $counts['pending'],

            'undefined' => $counts['undefined'],

            ...($includeDetails ? [
                'rows' => $records
                    ->sortByDesc('issue_date')
                    ->map(
                        fn (WorkPermit $record): array => [

                            $record->permit_number ?: '-',

                            $this->reportText(
                                $record->work_description
                            ),

                            $record->valid_from
                                ?->format('d.m.Y. H:i') ?? '-',

                            $record->valid_until
                                ?->format('d.m.Y. H:i') ?? '-',

                            $record->extension_valid_from
                                ?->format('d.m.Y. H:i') ?? '-',

                            $record->extension_valid_until
                                ?->format('d.m.Y. H:i') ?? '-',

                            $permitStatuses[
                                $record->getKey()
                            ] ?? '-',
                        ]
                    )
                    ->values()
                    ->all(),
            ] : []),

            'view_url' =>
                WorkPermitResource::getUrl(
                    'index',
                    [
                        'filters' => [
                            'work_location_id' => [
                                'value' =>
                                    (string) $location->getKey(),
                            ],

                            'status' => [
                                'value' => 'active',
                            ],
                        ],
                    ]
                ),

            'create_url' =>
                $canCreate
                    ? WorkPermitResource::getUrl(
                        'create',
                        [
                            'work_location_id' =>
                                $location->getKey(),
                        ]
                    )
                    : null,
        ];
    }

    public function inspections(
        WorkLocation $location,
        bool $includeDetails = false
    ): ?array {
        if (! $this->canViewInspections($location)) {
            return null;
        }

        /*
         * Podaci se čitaju iz postojeće centralne
         * evidencije Nadzora i 5S.
         *
         * Ne kreiramo dodatne zapise niti
         * zasebne statističke tablice.
         */

        $records = InspectionResource::getEloquentQuery()
            ->withoutTrashed()
            ->where(
                'inspections.user_id',
                $location->user_id
            )
            ->where(
                'inspections.work_location_id',
                $location->getKey()
            )
            ->get()
            ->filter(
                fn (Inspection $record): bool =>
                    InspectionResource::canView($record)
            );

        $fiveSCount = $records
            ->where('inspection_type', 'five_s')
            ->count();

        $generalCount =
            $records->count() - $fiveSCount;

        $user = auth()->user();

        $canCreate =
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId()
                === (int) $location->user_id
            && $location->isAvailableForAssignments()
            && InspectionResource::canCreate();

        return [
            'total' => $records->count(),

            'general' => $generalCount,

            'five_s' => $fiveSCount,

            ...($includeDetails ? [
                'rows' => $records
                    ->sortByDesc('performed_at')
                    ->map(
                        function (Inspection $record): array {

                            $score =
                                $record->inspection_type === 'five_s'
                                    ? $record->calculateFiveSScore()
                                    : null;

                            return [

                                $record->number ?: '-',

                                $record->performed_at
                                    ?->format('d.m.Y.') ?? '-',

                                $this->reportText(
                                    $record->title
                                ),

                                $record->inspection_type === 'five_s'
                                    ? '5S nadzor'
                                    : 'Nadzor',

                                (int) $record->findings()->count(),

                                $score !== null
                                    ? $score . '%'
                                    : '-',
                            ];
                        }
                    )
                    ->values()
                    ->all(),
            ] : []),

            'view_url' =>
                InspectionResource::getUrl(
                    'index',
                    [
                        'filters' => [
                            'work_location_id' => [
                                'value' =>
                                    (string) $location->getKey(),
                            ],
                        ],
                    ]
                ),

            'create_url' =>
                $canCreate
                    ? InspectionResource::getUrl(
                        'create',
                        [
                            'work_location_id' =>
                                $location->getKey(),

                            'inspection_type' =>
                                'general',
                        ]
                    )
                    : null,

            'create_five_s_url' =>
                $canCreate
                    ? InspectionResource::getUrl(
                        'create',
                        [
                            'work_location_id' =>
                                $location->getKey(),

                            'inspection_type' =>
                                'five_s',
                        ]
                    )
                    : null,
        ];
    }

    public function observations(
        WorkLocation $location,
        bool $includeDetails = false
    ): ?array {
        if (! $this->canViewObservations($location)) {
            return null;
        }

        /*
         * Podaci se čitaju iz postojeće centralne
         * evidencije Zapažanja.
         *
         * Ne kreiramo dodatne zapise niti
         * zasebne statističke tablice.
         */

        $records = ObservationResource::getEloquentQuery()
            ->withoutTrashed()
            ->where(
                'observations.user_id',
                $location->user_id
            )
            ->where(
                'observations.work_location_id',
                $location->getKey()
            )
            ->get()
            ->filter(
                fn (Observation $record): bool =>
                    ObservationResource::canView($record)
            );

        $statuses = $records->countBy('status');

        $user = auth()->user();

        $canCreate =
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId()
                === (int) $location->user_id
            && $location->isAvailableForAssignments()
            && ObservationResource::canCreate();

        return [
            'total' => $records->count(),

            'not_started' =>
                (int) $statuses->get('Not started', 0),

            'in_progress' =>
                (int) $statuses->get('In progress', 0),

            'completed' =>
                (int) $statuses->get('Complete', 0),

            ...($includeDetails ? [
                'rows' => $records
                    ->sortByDesc('incident_date')
                    ->map(
                        fn (Observation $record): array => [

                            $record->incident_date
                                ?->format('d.m.Y.') ?? '-',

                            match ($record->observation_type) {
                                'Near Miss' => 'Near Miss',
                                'Negative Observation' =>
                                    'Negativno zapažanje',
                                'Positive Observation' =>
                                    'Pozitivno zapažanje',
                                default =>
                                    $record->observation_type ?: '-',
                            },

                            match ($record->priority) {
                                'low' => 'Nizak',
                                'medium' => 'Srednji',
                                'high' => 'Visok',
                                'critical' => 'Kritičan',
                                default =>
                                    $record->priority ?: '-',
                            },

                            $this->reportText(
                                $record->item
                            ),

                            $this->reportText(
                                $record->responsible
                            ),

                            $record->target_date
                                ?->format('d.m.Y.') ?? '-',

                            match ($record->status) {
                                'Not started' => 'Nije započeto',
                                'In progress' => 'U tijeku',
                                'Complete' => 'Završeno',
                                default =>
                                    $record->status ?: '-',
                            },
                        ]
                    )
                    ->values()
                    ->all(),
            ] : []),

            'view_url' =>
                ObservationResource::getUrl(
                    'index',
                    [
                        'filters' => [
                            'work_location_id' => [
                                'value' =>
                                    (string) $location->getKey(),
                            ],

                            'record_state' => [
                                'value' => 'active',
                            ],
                        ],
                    ]
                ),

            'create_url' =>
                $canCreate
                    ? ObservationResource::getUrl(
                        'create',
                        [
                            'work_location_id' =>
                                $location->getKey(),
                        ]
                    )
                    : null,
        ];
    }

    /*
     * Sažeti tekst za zbirne izvještaje lokacije.
     *
     * Izvorni sadržaj zapisa ostaje nepromijenjen.
     */
    protected function reportText(
        ?string $value
    ): string {

        $value = Str::squish(
            (string) $value
        );

        if ($value === '') {
            return '-';
        }

        return Str::limit(
            $value,
            300,
            '...'
        );
    }
}