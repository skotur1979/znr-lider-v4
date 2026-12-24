<?php

namespace App\Services;

use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\Observations\ObservationResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Filament\Resources\WorkTasks\WorkTaskResource;
use App\Models\InspectionFinding;
use App\Models\Observation;
use App\Models\User;
use App\Models\WorkTask;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

class ActionPlanService
{
    public const SOURCES = [
        'observations' => 'Zapažanja',
        'inspections' => 'Nadzori',
        'five_s' => '5S nadzori',
        'work_tasks' => 'Radni zadaci',
    ];

    public const STATUSES = [
        'open' => 'Nije započeto',
        'in_progress' => 'U tijeku',
        'closed' => 'Završeno',
        'transferred' => 'Pretvoreno u zapažanje',
    ];

    /**
     * Pristup akcijskom planu.
     *
     * Korisnik mora imati pravo pregleda barem
     * jednog od izvornih modula.
     */
    public function canAccess(): bool
    {
        $user = Auth::user();

        if (
            ! $user instanceof User
            || ! $user->canAccessApplication()
        ) {
            return false;
        }

        return $this->canViewSource(
            ObservationResource::class
        )
            || $this->canViewSource(
                InspectionResource::class
            )
            || $this->canViewSource(
                WorkTaskResource::class
            );
    }

    /**
     * Provjera postojećih ovlasti izvornog modula.
     */
    private function canViewSource(
        string $resource
    ): bool {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        $module = $resource::moduleKey();

        return filled($module)
            && $user->canViewModuleRecords($module)
            && $resource::canViewAny();
    }

    /**
     * Objedinjeni prikaz svih korisniku dostupnih
     * aktivnosti.
     *
     * Ovaj servis ne stvara, ne ažurira i ne briše
     * zapise u bazi.
     */
    public function rows(): Collection
    {
        abort_unless(
            $this->canAccess(),
            403
        );

        $rows = collect();

        if (
            $this->canViewSource(
                ObservationResource::class
            )
        ) {
            $this->appendObservations($rows);
        }

        if (
            $this->canViewSource(
                InspectionResource::class
            )
        ) {
            $this->appendInspectionFindings($rows);
        }

        if (
            $this->canViewSource(
                WorkTaskResource::class
            )
        ) {
            $this->appendWorkTasks($rows);
        }

        return $rows;
    }

    /**
     * Negativna zapažanja i Near Miss.
     *
     * Pozitivna i arhivirana zapažanja nisu
     * dio akcijskog plana.
     */
    private function appendObservations(
        Collection $rows
    ): void {
        $records = ObservationResource::getEloquentQuery()
            ->whereNull('observations.deleted_at')
            ->whereIn(
                'observations.observation_type',
                [
                    'Negative Observation',
                    'Near Miss',
                ]
            )
            ->with([
                'user',
                'workLocation',
                'responsibleUser',
            ])
            ->get();

        foreach ($records as $record) {
            if (
                ! ObservationResource::canView(
                    $record
                )
            ) {
                continue;
            }

            $key = 'observation-' . $record->id;

            $status = match ($record->status) {
                'Complete' => 'closed',
                'In progress' => 'in_progress',
                default => 'open',
            };

            $assignedUser =
                $record->responsibleUser;

            if (
                $assignedUser
                && (
                    $assignedUser->isSuperAdmin()
                    || (int) $assignedUser->ownerId()
                        !== (int) $record->user_id
                )
            ) {
                $assignedUser = null;
            }

            $responsible = filled(
                $record->responsible
            )
                ? $record->responsible
                : $assignedUser?->name;

            $rows->put(
                $key,
                $this->makeRow([
                    'id' => $key,

                    'owner_id' =>
                        (int) $record->user_id,

                    'organization' =>
                        $this->organizationName($record),

                    'source_keys' => [
                        'observations',
                    ],

                    'source_reference' =>
                        $record->observation_type === 'Near Miss'
                            ? 'NM - Skoro nezgoda'
                            : 'Negativno zapažanje',

                    'activity' =>
                        filled($record->action)
                            ? $record->action
                            : $record->item,

                    'location' =>
                        $this->locationName($record),

                    'responsible' =>
                        $responsible,

                    'assigned_user' =>
                        $assignedUser?->name,

                    'priority' =>
                        $record->priority,

                    'status' =>
                        $status,

                    'due_date' =>
                        $record->target_date?->format(
                            'Y-m-d'
                        ),

                    'completed_at' =>
                        $record->completed_at?->format(
                            'Y-m-d'
                        ),

                    'mine' =>
                        $assignedUser !== null
                        && (int) $assignedUser->id
                            === (int) Auth::id(),

                    'url' =>
                        ObservationResource::getUrl(
                            'view',
                            [
                                'record' => $record,
                            ]
                        ),

                    'url_label' =>
                        'Otvori',
                ])
            );
        }
    }

    /**
     * Nalazi običnih i 5S nadzora.
     *
     * Prikazuju se samo nalazi koji zahtijevaju
     * provedbu aktivnosti.
     */
    private function appendInspectionFindings(
        Collection $rows
    ): void {
        $inspectionQuery =
            InspectionResource::getEloquentQuery()
                ->whereNull(
                    'inspections.deleted_at'
                )
                ->select('inspections.id');

        $findings = InspectionFinding::query()
            ->whereIn(
                'inspection_id',
                $inspectionQuery
            )
            ->where(
                'action_required',
                true
            )
            ->whereNotIn(
                'workflow_status',
                [
                    'rejected',
                    'resolved_no_action',
                ]
            )
            ->with([
                'inspection.user',
                'inspection.workLocation',
            ])
            ->get();

        foreach ($findings as $finding) {
            $inspection =
                $finding->inspection;

            if (
                ! $inspection
                || $inspection->trashed()
                || ! InspectionResource::canView(
                    $inspection
                )
            ) {
                continue;
            }

            $source =
                $inspection->inspection_type === 'five_s'
                    ? 'five_s'
                    : 'inspections';

            /*
             * Ako je povezano zapažanje dostupno
             * trenutnom korisniku, prikazujemo
             * samo jednu korektivnu radnju.
             */
            if ($finding->observation_id) {
                $observationKey =
                    'observation-'
                    . $finding->observation_id;

                $observationRow =
                    $rows->get(
                        $observationKey
                    );

                if (
                    $observationRow
                    && (int) $observationRow['owner_id']
                        === (int) $inspection->user_id
                ) {
                    $observationRow['source_keys'] =
                        array_values(
                            array_unique([
                                ...$observationRow['source_keys'],
                                $source,
                            ])
                        );

                    $observationRow['source'] =
                        $this->sourceLabel(
                            $observationRow['source_keys']
                        );

                    $rows->put(
                        $observationKey,
                        $observationRow
                    );

                    continue;
                }
            }

            /*
             * Pretvoreni nalaz bez dostupnog
             * zapažanja ne prikazujemo kao
             * završenu ili zakašnjelu radnju.
             *
             * Ne zaključujemo status zapisa koji
             * korisnik nema pravo pregledavati.
             */
            $status = match (
                $finding->workflow_status
            ) {
                'closed' => 'closed',
                'in_progress' => 'in_progress',
                'converted_to_observation' => 'transferred',
                default => 'open',
            };

            $key =
                'inspection-finding-'
                . $finding->id;

            $canEdit =
                InspectionResource::canEdit(
                    $inspection
                );

            $rows->put(
                $key,
                $this->makeRow([
                    'id' => $key,

                    'owner_id' =>
                        (int) $inspection->user_id,

                    'organization' =>
                        $this->organizationName(
                            $inspection
                        ),

                    'source_keys' => [
                        $source,
                    ],

                    'source_reference' =>
                        $inspection->number,

                    'activity' =>
                        filled($finding->description)
                            ? $finding->description
                            : $finding->title,

                    'location' =>
                        $this->locationName(
                            $inspection
                        ),

                    'responsible' =>
                        $finding->responsible_person,

                    'assigned_user' =>
                        null,

                    /*
                     * Vrsta nalaza nije isto
                     * što i prioritet zapažanja.
                     */
                    'priority' =>
                        $finding->finding_status === 'critical'
                            ? 'critical'
                            : null,

                    'status' =>
                        $status,

                    'due_date' =>
                        $finding->due_date?->format(
                            'Y-m-d'
                        ),

                    'completed_at' =>
                        $status === 'closed'
                            ? $finding->resolved_at?->format(
                                'Y-m-d'
                            )
                            : null,

                    /*
                     * Nalazi imaju slobodan unos
                     * odgovorne osobe, a ne
                     * ID aplikacijskog korisnika.
                     */
                    'mine' => false,

                    'url' =>
                        $canEdit
                            ? InspectionResource::getUrl(
                                'edit',
                                [
                                    'record' => $inspection,
                                ]
                            )
                            : InspectionResource::getUrl(
                                'index'
                            ),

                    'url_label' =>
                        $canEdit
                            ? 'Otvori nadzor'
                            : 'Popis nadzora',
                ])
            );
        }
    }

    /**
     * Radni zadaci.
     *
     * Uključuje i zadatke nastale iz
     * operativnog dnevnika.
     *
     * Zadržavamo postojeći globalni visibility
     * scope i Resource tenant scope.
     */
    private function appendWorkTasks(
        Collection $rows
    ): void {
        $tasks = WorkTaskResource::getEloquentQuery()
            ->get();

        foreach ($tasks as $task) {
            if (
                ! WorkTaskResource::canView($task)
                || ! WorkTaskResource::canManageTask($task)
            ) {
                continue;
            }

            $key = 'work-task-' . $task->id;

            $canEdit =
                WorkTaskResource::canEdit($task);

            $rows->put(
                $key,
                $this->makeRow([
                    'id' => $key,

                    'owner_id' =>
                        (int) $task->user_id,

                    'organization' =>
                        $this->organizationName($task),

                    'source_keys' => [
                        'work_tasks',
                    ],

                    'source_reference' =>
                        $task->is_shared_with_organization
                            ? 'Organizacijski zadatak'
                            : 'Privatni zadatak',

                    'is_shared_with_organization' =>
                        (bool) $task->is_shared_with_organization,

                    'activity' =>
                        $task->title,

                    'description' =>
                        $task->description,

                    /*
                     * Radni zadaci trenutačno nemaju
                     * polja lokacije i odgovorne osobe.
                     *
                     * Autor zapisa nije nužno
                     * odgovorna osoba.
                     */
                    'location' => null,

                    'responsible' => null,

                    'assigned_user' => null,

                    'priority' => null,

                    'status' =>
                        $task->is_done
                            ? 'closed'
                            : 'open',

                    'due_date' =>
                        $task->due_date?->format(
                            'Y-m-d'
                        ),

                    'completed_at' =>
                        $task->completed_at?->format(
                            'Y-m-d'
                        ),

                    'mine' =>
                        (int) $task->created_by_user_id
                            === (int) Auth::id(),

                    'url' =>
                        $canEdit
                            ? WorkTaskResource::getUrl(
                                'edit',
                                [
                                    'record' => $task,
                                ]
                            )
                            : WorkTaskResource::getUrl(
                                'index'
                            ),

                    'url_label' =>
                        $canEdit
                            ? 'Otvori'
                            : 'Popis zadataka',
                ])
            );
        }
    }

    /**
     * Standardizacija podataka iz različitih modula.
     */
    private function makeRow(
        array $data
    ): array {
        $row = array_replace([
            'id' => null,
            'owner_id' => null,
            'organization' => null,
            'source_keys' => [],
            'source_reference' => null,
            'activity' => null,
            'description' => null,
            'location' => null,
            'responsible' => null,
            'assigned_user' => null,
            'priority' => null,
            'status' => 'open',
            'due_date' => null,
            'completed_at' => null,
            'mine' => false,
            'url' => null,
            'url_label' => 'Otvori',
        ], $data);

        $row['source'] =
            $this->sourceLabel(
                $row['source_keys']
            );

        $row['deadline'] =
            $this->deadlineStatus(
                $row['due_date'],
                $row['status']
            );

        return $row;
    }

    private function sourceLabel(
        array $keys
    ): string {
        return collect($keys)
            ->map(
                fn (string $key): string =>
                    self::SOURCES[$key] ?? $key
            )
            ->implode(' / ');
    }

    /**
     * Naziv organizacije.
     *
     * Koristi se za administrativni prikaz.
     */
    private function organizationName(
        Model $record
    ): ?string {
        $owner = $record->user;

        return $owner?->organization_name
            ?: $owner?->name;
    }

    /**
     * Povezana lokacija ima prednost nad
     * slobodno upisanim nazivom lokacije,
     * ali samo ako je korisnik smije vidjeti.
     */
    private function locationName(
        Model $record
    ): ?string {
        $location =
            $record->workLocation;

        if (
            $location
            && (int) $location->user_id
                === (int) $record->user_id
            && $this->canViewSource(
                WorkLocationResource::class
            )
            && WorkLocationResource::canView(
                $location
            )
        ) {
            return $location->name;
        }

        return filled($record->location)
            ? $record->location
            : null;
    }

    /**
     * Jedinstveno pravilo rokova.
     *
     * Crveno: datum prije današnjeg dana.
     * Žuto: danas ili unutar 30 dana.
     * Zeleno: više od 30 dana.
     * Sivo: rok nije definiran.
     */
    public function deadlineStatus(
        ?string $date,
        string $status
    ): string {
        if ($status === 'closed') {
            return 'closed';
        }

        if ($status === 'transferred') {
            return 'transferred';
        }

        if (blank($date)) {
            return 'no_date';
        }

        $today = Carbon::today(
            'Europe/Zagreb'
        );

        $deadline = Carbon::parse(
            $date,
            'Europe/Zagreb'
        )->startOfDay();

        if ($deadline->lt($today)) {
            return 'overdue';
        }

        if (
            $deadline->lte(
                $today->copy()->addDays(30)
            )
        ) {
            return 'due_soon';
        }

        return 'valid';
    }

    /**
     * Brojači svih korisniku dostupnih aktivnosti.
     */
    public function summary(
        Collection $rows
    ): array {
        $open = $rows->filter(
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

        return [
            'open' =>
                $open->count(),

            'overdue' =>
                $open->where(
                    'deadline',
                    'overdue'
                )->count(),

            'due_soon' =>
                $open->where(
                    'deadline',
                    'due_soon'
                )->count(),

            'closed' =>
                $rows->where(
                    'status',
                    'closed'
                )->count(),
        ];
    }

    /**
     * Operativni sažetak za voditelja.
     *
     * Koristi već autorizirane retke akcijskog plana.
     * Privatni radni zadaci nisu dio upravljačkog
     * izvještaja, čak ni kada ih korisnik smije vidjeti.
     *
     * Otvorene aktivnosti prikazuju trenutno stanje.
     * Završene aktivnosti filtriraju se prema
     * evidentiranom datumu završetka.
     */
    public function managementSummary(
        Collection $rows,
        int $ownerId,
        string $periodFrom,
        string $periodTo
    ): array {
        $visibleRows = $rows
            ->filter(
                function (array $row) use (
                    $ownerId
                ): bool {
                    if (
                        (int) ($row['owner_id'] ?? 0)
                        !== $ownerId
                    ) {
                        return false;
                    }

                    if (
                        in_array(
                            'work_tasks',
                            $row['source_keys'] ?? [],
                            true
                        )
                    ) {
                        return (
                            $row[
                                'is_shared_with_organization'
                            ] ?? false
                        ) === true;
                    }

                    return true;
                }
            )
            ->values();

        $summary =
            $this->summary($visibleRows);

        /*
         * Aktivnosti koje su trenutno završene
         * i imaju datum završetka u odabranom
         * mjesečnom razdoblju.
         */
        $closedInPeriod = $visibleRows
            ->filter(
                function (array $row) use (
                    $periodFrom,
                    $periodTo
                ): bool {
                    $completedAt =
                        $row['completed_at']
                        ?? null;

                    return
                        $row['status'] === 'closed'
                        && filled($completedAt)
                        && $completedAt >= $periodFrom
                        && $completedAt <= $periodTo;
                }
            )
            ->count();

        /*
         * Redoslijed prioriteta:
         *
         * 1. Prekoračeni rokovi.
         * 2. Rokovi unutar 30 dana.
         * 3. Aktivnosti bez roka.
         * 4. Ostale otvorene aktivnosti.
         *
         * Unutar skupine:
         * prioritet, datum roka, identifikator.
         */
        $priorityRows = $visibleRows
            ->filter(
                fn (array $row): bool =>
                    in_array(
                        $row['status'],
                        [
                            'open',
                            'in_progress',
                        ],
                        true
                    )
            )
            ->sortBy(
                fn (array $row): array => [
                    match ($row['deadline']) {
                        'overdue' => 0,
                        'due_soon' => 1,
                        'no_date' => 2,
                        'valid' => 3,
                        default => 4,
                    },

                    match ($row['priority'] ?? null) {
                        'critical' => 0,
                        'high' => 1,
                        'medium' => 2,
                        'low' => 3,
                        default => 4,
                    },

                    $row['due_date']
                        ?? '9999-12-31',

                    (string) $row['id'],
                ]
            )
            ->take(6)
            ->values();

        return [
            'open' =>
                $summary['open'],

            'overdue' =>
                $summary['overdue'],

            'due_soon' =>
                $summary['due_soon'],

            'closed_in_period' =>
                $closedInPeriod,

            'priority_rows' =>
                $priorityRows,
        ];
    }
}