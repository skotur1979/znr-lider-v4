<?php

namespace App\Services;

use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class WorkLocationActivityLinkService
{
    /*
    |--------------------------------------------------------------------------
    | Sigurnosna provjera poveznice aktivnosti s lokacijom
    |--------------------------------------------------------------------------
    |
    | Matični zapis ostaje u svojoj postojećoj evidenciji.
    |
    | Lokacija je opcionalna i ne mijenja postojeću
    | poslovnu logiku matičnog modula.
    |
    */
    public function options(
        ?Model $record = null,
        bool $includeInactive = false
    ): array {
        $user = auth()->user();

        if (
            ! $user
            || ! WorkLocationResource::canViewAny()
        ) {
            return [];
        }

        $ownerId = $record?->exists
            ? (int) $record->user_id
            : (
                $user->isSuperAdmin()
                    ? null
                    : (int) $user->ownerId()
            );

        if ($record?->exists && $ownerId <= 0) {
            return [];
        }

        if (
            ! $user->isSuperAdmin()
            && (
                $ownerId <= 0
                || $ownerId !== (int) $user->ownerId()
            )
        ) {
            return [];
        }

        if (
            $ownerId === null
            && ! $includeInactive
        ) {
            return [];
        }

        $currentId = $record?->work_location_id;

        return WorkLocationResource::getEloquentQuery()
            ->when(
                $ownerId !== null,
                fn ($query) =>
                    $query->where(
                        'work_locations.user_id',
                        $ownerId
                    )
            )
            ->orderBy('work_locations.name')
            ->get()
            ->filter(
                fn (WorkLocation $location): bool =>
                    WorkLocationResource::canView($location)
                    && (
                        $includeInactive
                        || $location->isAvailableForAssignments()
                        || (
                            $currentId !== null
                            && (int) $location->getKey()
                                === (int) $currentId
                        )
                    )
            )
            ->mapWithKeys(
                fn (WorkLocation $location): array => [
                    $location->getKey() =>
                        $location->name
                        . (
                            $location->isAvailableForAssignments()
                                ? ''
                                : ' (neaktivna ili završena)'
                        ),
                ]
            )
            ->all();
    }

    public function canShowSelector(
        ?Model $record = null
    ): bool {
        $options = $this->options($record);

        if ($record?->work_location_id !== null) {
            return array_key_exists(
                $record->work_location_id,
                $options
            );
        }

        return $options !== [];
    }
    public function validate(Model $record): void
    {
        $locationId =
            $record->getAttributes()['work_location_id']
            ?? null;

        $originalLocationId =
            $record->getRawOriginal('work_location_id');

        /*
         * Zapisi koji nisu povezani s lokacijom
         * nastavljaju raditi kao i do sada.
         */

        if (
            $locationId === null
            && $originalLocationId === null
        ) {
            return;
        }

        $user = auth()->user();

        $ownerId = (int) $record->user_id;

        /*
         * Vlasništvo povezanog matičnog zapisa
         * ne smije se promijeniti.
         */

        if (
            $record->exists
            && $record->isDirty('user_id')
        ) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Nije dopuštena promjena vlasništva povezanog zapisa.',
            ]);
        }

        /*
         * Dodatna zaštita organizacije.
         */

        if (
            $user
            && ! $user->isSuperAdmin()
            && (int) $user->ownerId() !== $ownerId
        ) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Zapis ne pripada vašoj organizaciji.',
            ]);
        }

        /*
         * Postojeća nepromijenjena poveznica
         * ostaje sačuvana.
         *
         * Time omogućavamo nastavak uređivanja
         * aktivnosti na završenim, deaktiviranim
         * ili arhiviranim lokacijama.
         */

        if (
            $record->exists
            && ! $record->isDirty('work_location_id')
        ) {
            return;
        }

        /*
         * Za povezivanje ili uklanjanje poveznice
         * korisnik mora imati pravo pregleda lokacija.
         */

        if (
            ! $user
            || $ownerId <= 0
            || ! WorkLocationResource::canViewAny()
        ) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Nemate ovlasti za povezivanje zapisa s lokacijom.',
            ]);
        }

        /*
         * Uklanjanje postojeće poveznice je dopušteno.
         * Matični zapis pritom ostaje sačuvan.
         */

        if ($locationId === null) {
            return;
        }

        /*
         * Provjera ispravnosti ID-a.
         */

        if (
            (! is_int($locationId) && ! is_string($locationId))
            || preg_match(
                '/^[1-9][0-9]*$/D',
                (string) $locationId
            ) !== 1
        ) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Odabrana lokacija nije ispravna.',
            ]);
        }

        $locationId = filter_var(
            $locationId,
            FILTER_VALIDATE_INT,
            [
                'options' => [
                    'min_range' => 1,
                ],
            ]
        );

        if ($locationId === false) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Odabrana lokacija nije ispravna.',
            ]);
        }

        /*
         * Lokacija mora pripadati istoj organizaciji
         * kao i matični zapis.
         *
         * Koristimo postojeći autorizirani Resource
         * query umjesto zasebne logike pristupa.
         */

        /*
         * Koristimo isti redoslijed zaključavanja
         * kao kod upravljanja životnim ciklusom lokacije:
         *
         * 1. vlasnik organizacije
         * 2. lokacija
         *
         * Zaključavanje vrijedi tijekom stvarnog
         * transakcijskog spremanja matičnog zapisa.
         */

        $connection = $record->getConnection();

        $useLock =
            $connection->transactionLevel() > 0;

        if ($useLock) {

            $owner = $connection
                ->table('users')
                ->where('id', $ownerId)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (! $owner) {
                throw ValidationException::withMessages([
                    'data.work_location_id' =>
                        'Organizacija nije dostupna.',
                ]);
            }
        }

        $locationQuery =
            WorkLocationResource::getEloquentQuery()
                ->where('work_locations.user_id', $ownerId)
                ->whereKey($locationId);

        if ($useLock) {
            $locationQuery->lockForUpdate();
        }

        $location = $locationQuery->first();

        if (
            ! $location instanceof WorkLocation
            || ! WorkLocationResource::canView($location)
        ) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Odabrana lokacija nije dostupna.',
            ]);
        }

        /*
         * Nove aktivnosti povezujemo samo s aktivnim
         * i nearhiviranim lokacijama.
         */

        if (! $location->isAvailableForAssignments()) {
            throw ValidationException::withMessages([
                'data.work_location_id' =>
                    'Odabrana lokacija nije aktivna.',
            ]);
        }
    }
}