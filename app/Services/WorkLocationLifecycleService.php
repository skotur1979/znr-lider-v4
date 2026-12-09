<?php

namespace App\Services;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\User;
use App\Models\WorkLocation;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WorkLocationLifecycleService
{
    /*
    |--------------------------------------------------------------------------
    | Povezani moduli
    |--------------------------------------------------------------------------
    */

    private const ASSIGNMENT_TYPES = [
        WorkLocationAssignmentService::EMPLOYEES,
        WorkLocationAssignmentService::MACHINES,
        WorkLocationAssignmentService::FIRES,
        WorkLocationAssignmentService::CHEMICALS,
        WorkLocationAssignmentService::FIRST_AID,
        WorkLocationAssignmentService::MISCELLANEOUS,
        WorkLocationAssignmentService::DOCUMENTATION,
    ];

    /*
    |--------------------------------------------------------------------------
    | Završetak radilišta ili gradilišta
    |--------------------------------------------------------------------------
    */

    public function complete(
        WorkLocation $location,
        string $actualEndDate
    ): int {
        Validator::make(
            ['actual_end_date' => $actualEndDate],
            [
                'actual_end_date' => [
                    'required',
                    'date_format:Y-m-d',
                    'before_or_equal:today',
                ],
            ]
        )->validate();

        return DB::transaction(
            function () use (
                $location,
                $actualEndDate
            ): int {

                $record = $this->lockLocation(
                    $location
                );

                if (! $record->isTemporary()) {

                    throw ValidationException::withMessages([
                        'status' =>
                            'Završetak je dostupan samo za radilišta i gradilišta.',
                    ]);
                }

                if (
                    $record->status
                    === WorkLocation::STATUS_COMPLETED
                ) {
                    throw ValidationException::withMessages([
                        'status' =>
                            'Radilište je već završeno.',
                    ]);
                }

                $endDate = Carbon::createFromFormat(
                    'Y-m-d',
                    $actualEndDate
                )->startOfDay();

                if (
                    $record->start_date
                    && $endDate->lt(
                        $record->start_date
                    )
                ) {
                    throw ValidationException::withMessages([
                        'actual_end_date' =>
                            'Datum završetka ne može biti prije datuma početka radova.',
                    ]);
                }

                $closedAssignments =
                    $this->closeAssignments(
                        $record,
                        'location_completed'
                    );

                $record->status =
                    WorkLocation::STATUS_COMPLETED;

                $record->actual_end_date =
                    $actualEndDate;

                $this->saveLocation($record);

                return $closedAssignments;
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Deaktiviranje lokacije
    |--------------------------------------------------------------------------
    */

    public function deactivate(
        WorkLocation $location
    ): int {
        return DB::transaction(
            function () use ($location): int {

                $record = $this->lockLocation(
                    $location
                );

                if (
                    $record->status
                    !== WorkLocation::STATUS_ACTIVE
                ) {
                    throw ValidationException::withMessages([
                        'status' =>
                            'Deaktivirati se može samo aktivna lokacija.',
                    ]);
                }

                $closedAssignments =
                    $this->closeAssignments(
                        $record,
                        'location_deactivated'
                    );

                $record->status =
                    WorkLocation::STATUS_INACTIVE;

                $this->saveLocation($record);

                return $closedAssignments;
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Ponovno aktiviranje neaktivne lokacije
    |--------------------------------------------------------------------------
    */

    public function reactivate(
        WorkLocation $location
    ): void {
        DB::transaction(
            function () use ($location): void {

                $record = $this->lockLocation(
                    $location
                );

                if (
                    $record->status
                    !== WorkLocation::STATUS_INACTIVE
                ) {
                    throw ValidationException::withMessages([
                        'status' =>
                            'Ponovno aktivirati se može samo neaktivna lokacija.',
                    ]);
                }

                if ($record->hasOpenAssignments()) {

                    throw ValidationException::withMessages([
                        'status' =>
                            'Lokacija ima nezaključene dodjele koje je potrebno provjeriti.',
                    ]);
                }

                $record->status =
                    WorkLocation::STATUS_ACTIVE;

                $this->saveLocation($record);
            },
            3
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Arhiviranje lokacije
    |--------------------------------------------------------------------------
    */

    public function archive(
        WorkLocation $location
    ): int {
        return DB::transaction(
            function () use ($location): int {

                $record = $this->lockLocation(
                    $location
                );

                $closedAssignments =
                    $this->closeAssignments(
                        $record,
                        'location_archived'
                    );

                /*
                 * Završeno radilište zadržava
                 * status i stvarni datum završetka.
                 */

                if (
                    $record->status
                    !== WorkLocation::STATUS_COMPLETED
                ) {
                    $record->status =
                        WorkLocation::STATUS_INACTIVE;
                }

                $record->archived_at = now();

                $this->saveLocation($record);

                return $closedAssignments;
            },
            3
        );
    }
        /*
    |--------------------------------------------------------------------------
    | Sigurno brisanje lokacije ili radilista
    |--------------------------------------------------------------------------
    */

    public function deleteLocation(
        WorkLocation $location
    ): int {
        return DB::transaction(
            function () use ($location): int {

                /*
                 * Ponovno ucitavanje zapisa uz provjeru
                 * vlasnistva i zakljucavanje lokacije.
                 */

                abort_unless(
                    WorkLocationResource::canDelete($location),
                    403
                );

                /*
                 * Zakljucavanje vlasnika prije lokacije.
                 *
                 * Isti redoslijed kao kod dodjele,
                 * premjestanja i razduzivanja resursa.
                 */

                User::query()
                    ->whereKey($location->user_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $record =
                    WorkLocationResource::getEloquentQuery()
                        ->whereKey($location->getKey())
                        ->where(
                            'user_id',
                            $location->user_id
                        )
                        ->lockForUpdate()
                        ->firstOrFail();

                abort_unless(
                    WorkLocationResource::canDelete($record),
                    403
                );

                /*
                 * Zakljucujemo sve aktivne dodjele.
                 *
                 * Koristimo postojecu poslovnu logiku
                 * i postojece sigurnosne provjere.
                 *
                 * Maticni resursi se ne mijenjaju
                 * niti se fizicki brisu.
                 */

                $closedAssignments =
                    $this->closeAssignments(
                        $record,
                        'location_deleted'
                    );

                /*
                 * Dodatna zastita kod svih postojecih
                 * i naknadno povezanih modula.
                 */

                if (! $record->canBeDeletedSafely()) {

                    throw ValidationException::withMessages([
                        'location' =>
                            'Nisu zaključene sve aktivne dodjele lokacije.',
                    ]);
                }

                /*
                 * Soft delete.
                 *
                 * Povijest dodjela, podaci lokacije,
                 * status, datumi i prilozi ostaju
                 * sacuvani.
                 */

                if (! $record->delete()) {

                    throw new \RuntimeException(
                        'Brisanje lokacije nije uspjelo.'
                    );
                }

                return $closedAssignments;
            },
            3
        );
    }
    /*
    |--------------------------------------------------------------------------
    | Provjera korisnika i zaključavanje lokacije
    |--------------------------------------------------------------------------
    */

    protected function lockLocation(
        WorkLocation $location
    ): WorkLocation {
                $user = Auth::user();

        abort_unless(
            $user instanceof User,
            403
        );

        abort_unless(
            WorkLocationResource::canEdit($location),
            403
        );

        /*
         * Zakljucavanje vlasnika organizacije.
         *
         * Koristimo isti redoslijed zakljucavanja
         * kao WorkLocationAssignmentService.
         */

        User::query()
            ->whereKey($location->user_id)
            ->lockForUpdate()
            ->firstOrFail();

        $query = WorkLocation::query()
            ->whereKey(
                $location->getKey()
            )
            ->where(
                'user_id',
                $location->user_id
            );

        if (! $user->isSuperAdmin()) {

            $query->where(
                'user_id',
                $user->ownerId()
            );
        }

        $record = $query
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            WorkLocationResource::canEdit($record),
            403
        );

        return $record;
    }

    /*
    |--------------------------------------------------------------------------
    | Zaključivanje svih otvorenih dodjela
    |--------------------------------------------------------------------------
    */

    protected function closeAssignments(
        WorkLocation $location,
        string $reason
    ): int {
        $user = Auth::user();

        abort_unless(
            $user instanceof User,
            403
        );

        $service = app(
            WorkLocationAssignmentService::class
        );

        $closedAt = now();

        $total = 0;

        /*
         * Koristimo postojeću konfiguraciju
         * zajedničkog servisa dodjela.
         */

        foreach (self::ASSIGNMENT_TYPES as $type) {

            $definition =
                $service->definition($type);

            $assignmentClass =
                $definition['assignment'];

            $resourceClass =
                $definition['resource'];

            $assignments =
                $assignmentClass::query()
                    ->where(
                        'work_location_id',
                        $location->getKey()
                    )
                    ->open()
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

            if ($assignments->isEmpty()) {
                continue;
            }

            /*
             * Korisnik mora imati pravo upravljanja
             * svim modulima čije se dodjele zaključuju.
             */

            abort_unless(
                $resourceClass::canViewAny()
                && (
                    $user->isSuperAdmin()
                    || $user->hasModulePermission(
                        $type,
                        'update'
                    )
                ),
                403
            );

            foreach ($assignments as $assignment) {

                $this->ensureResourceAccess(
                    $location,
                    $definition,
                    $assignment
                );

                /*
                 * Mijenjamo samo podatke dodjele.
                 *
                 * Matični zapis, naziv, datum dodjele,
                 * prilozi i napomena ostaju sačuvani.
                 */

                $assignment->forceFill([
                    'ended_at' => $closedAt,

                    'ended_by_user_id' =>
                        $user->getKey(),

                    'end_reason' => $reason,
                ]);

                if (! $assignment->save()) {

                    throw new \RuntimeException(
                        'Zaključivanje dodjele nije uspjelo.'
                    );
                }

                $total++;
            }
        }

        /*
         * Dodatna zaštita kod budućih modula.
         *
         * Ako postoji otvorena dodjela koja nije
         * obuhvaćena konfiguracijom, cijela radnja
         * se poništava.
         */

        if ($location->hasOpenAssignments()) {

            throw ValidationException::withMessages([
                'status' =>
                    'Nisu zaključene sve dodjele lokacije.',
            ]);
        }

        return $total;
    }

    /*
    |--------------------------------------------------------------------------
    | Provjera vlasništva matičnog resursa
    |--------------------------------------------------------------------------
    */

    protected function ensureResourceAccess(
        WorkLocation $location,
        array $definition,
        \Illuminate\Database\Eloquent\Model $assignment
    ): void {
        $foreignKey =
            $definition['foreign_key'];

        $resourceId =
            $assignment->getAttribute(
                $foreignKey
            );

        /*
         * Trajno obrisani matični resurs ima
         * NULL strani ključ. Povijest ostaje.
         */

        if ($resourceId === null) {
            return;
        }

        $modelClass =
            $definition['model'];

        $resourceClass =
            $definition['resource'];

        $query = $modelClass::query();

        if (
            in_array(
                SoftDeletes::class,
                class_uses_recursive($modelClass),
                true
            )
        ) {
            $query->withTrashed();
        }

        $resource = $query
            ->whereKey($resourceId)
            ->lockForUpdate()
            ->firstOrFail();

        abort_unless(
            (int) $resource->user_id
                === (int) $location->user_id,
            403
        );

        /*
         * Kod soft-deleted matičnog zapisa
         * zaključujemo samo njegovu dodjelu.
         */

        if (
            method_exists($resource, 'trashed')
            && $resource->trashed()
        ) {
            return;
        }

        abort_unless(
            $resourceClass::canView($resource)
            && $resourceClass::canEdit($resource),
            403
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Spremanje statusa lokacije
    |--------------------------------------------------------------------------
    */

    protected function saveLocation(
        WorkLocation $location
    ): void {
        if (! $location->save()) {

            throw new \RuntimeException(
                'Promjena statusa lokacije nije uspjela.'
            );
        }
    }
}