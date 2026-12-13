<?php

namespace App\Filament\Resources\Inspections\Pages;

use App\Filament\Concerns\InteractsWithModulePagePermissions;
use App\Filament\Resources\Inspections\InspectionResource;
use App\Filament\Resources\WorkLocations\WorkLocationResource;
use App\Models\WorkLocation;
use Filament\Resources\Pages\CreateRecord;
use Livewire\Attributes\Locked;

class CreateInspection extends CreateRecord
{
    use InteractsWithModulePagePermissions;

    protected static string $resource =
        InspectionResource::class;

    #[Locked]
    public ?int $validatedWorkLocationId = null;

    public function mount(): void
    {
        if (
            $this->redirectIfMissingModulePermission(
                'create'
            )
        ) {
            return;
        }

        /*
         * Optional work location context.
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

    protected function beforeCreate(): void
    {
        $this->haltIfMissingModulePermission(
            'create'
        );
    }

    protected function mutateFormDataBeforeCreate(
        array $data
    ): array {

        $data =
            InspectionResource::fillOwnershipData(
                $data
            );

        /*
         * Never trust the location ID submitted
         * by the browser when the inspection was
         * opened from a work location.
         */

        if ($this->validatedWorkLocationId !== null) {

            $workLocation =
                $this->resolveWorkLocationOrFail(
                    $this->validatedWorkLocationId
                );

            abort_unless(
                (int) ($data['user_id'] ?? 0)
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
         * Return to the work location when the
         * inspection was created from its overview.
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

        return $this->getResource()::getUrl(
            'index'
        );
    }

    protected function resolveWorkLocationOrFail(
        int $locationId
    ): WorkLocation {

        $user = auth()->user();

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