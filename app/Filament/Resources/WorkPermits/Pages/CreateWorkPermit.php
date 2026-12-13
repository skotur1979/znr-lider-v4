<?php

namespace App\Filament\Resources\WorkPermits\Pages;

use App\Filament\Resources\WorkPermits\WorkPermitResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

class CreateWorkPermit extends CreateRecord
{
    protected static string $resource = WorkPermitResource::class;

    #[Locked]
    public ?int $validatedWorkLocationId = null;

    public function mount(): void
    {
        abort_unless(
            WorkPermitResource::canCreate(),
            403
        );

        /*
         * Neobavezni kontekst lokacije ili radilišta.
         */

        $requestedWorkLocationId =
            request()->query('work_location_id');

        if ($requestedWorkLocationId !== null) {

            abort_unless(
                is_int($requestedWorkLocationId)
                || (
                    is_string($requestedWorkLocationId)
                    && preg_match(
                        '/^[1-9][0-9]*$/D',
                        $requestedWorkLocationId
                    ) === 1
                ),
                404
            );

            $locationId = filter_var(
                $requestedWorkLocationId,
                FILTER_VALIDATE_INT,
                [
                    'options' => [
                        'min_range' => 1,
                    ],
                ]
            );

            abort_if(
                $locationId === false,
                404
            );

            $workLocation =
                $this->resolveWorkLocationOrFail(
                    $locationId
                );

            $this->validatedWorkLocationId =
                (int) $workLocation->getKey();
        }

        parent::mount();
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = Auth::user();

        if (! $user) {
            abort(403);
        }

        /*
         * Dozvola za rad je poslovni zapis organizacije.
         *
         * Superadmin može pregledavati zapise organizacija,
         * ali ih ne kreira u njihovo ime.
         */
        if ($user->isSuperAdmin()) {
            abort(403);
        }

        abort_unless(
            WorkPermitResource::canCreate(),
            403
        );

        $ownerId = $user->ownerId();

        if (! $ownerId) {
            abort(403);
        }

        /*
         * Ownership uvijek postavljamo serverski.
         *
         * Ne vjerujemo eventualnom user_id iz forme,
         * URL-a ili Livewire statea.
         */
        $data['user_id'] = $ownerId;

        /*
         * Ako je obrazac otvoren iz lokacije,
         * ponovno provjeravamo aktualnu lokaciju.
         */

        if ($this->validatedWorkLocationId !== null) {

            $workLocation =
                $this->resolveWorkLocationOrFail(
                    $this->validatedWorkLocationId
                );

            abort_unless(
                (int) $data['user_id']
                    === (int) $workLocation->user_id,
                403
            );

            $data['work_location_id'] =
                (int) $workLocation->getKey();
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        /*
         * Povratak na pregled lokacije nakon
         * kreiranja dozvole iz lokacije.
         */

        if (
            $this->validatedWorkLocationId !== null
            && WorkLocationResource::canViewAny()
        ) {

            $workLocation =
                WorkLocationResource::getEloquentQuery()
                    ->whereKey(
                        $this->validatedWorkLocationId
                    )
                    ->where(
                        'work_locations.user_id',
                        $this->getRecord()->user_id
                    )
                    ->first();

            if (
                $workLocation instanceof WorkLocation
                && WorkLocationResource::canView(
                    $workLocation
                )
            ) {
                return WorkLocationResource::getUrl(
                    'view',
                    [
                        'record' => $workLocation,
                    ]
                );
            }
        }

        return static::getResource()::getUrl('index');
    }

    protected function resolveWorkLocationOrFail(
        int $locationId
    ): WorkLocation {

        $user = Auth::user();

        abort_unless(
            $user
            && ! $user->isSuperAdmin()
            && WorkLocationResource::canViewAny(),
            403
        );

        $workLocation =
            WorkLocationResource::getEloquentQuery()
                ->whereKey($locationId)
                ->where(
                    'work_locations.user_id',
                    $user->ownerId()
                )
                ->firstOrFail();

        abort_unless(
            WorkLocationResource::canView(
                $workLocation
            )
            && $workLocation->isAvailableForAssignments(),
            404
        );

        return $workLocation;
    }
}