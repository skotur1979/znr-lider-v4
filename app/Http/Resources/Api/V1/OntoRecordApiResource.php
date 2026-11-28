<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OntoRecordApiResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $organization = $this->resource->relationLoaded(
            'organization'
        )
            ? $this->resource->getRelation('organization')
            : null;

        $location = $this->resource->relationLoaded(
            'organizationLocation'
        )
            ? $this->resource->getRelation(
                'organizationLocation'
            )
            : null;

        $wasteType = $this->resource->relationLoaded(
            'wasteType'
        )
            ? $this->resource->getRelation('wasteType')
            : null;

        /*
         * Lokacija mora pripadati organizaciji
         * navedenoj na ONTO obrascu.
         */
        if (
            $location !== null
            && (
                $organization === null
                || (int) $location->waste_organization_id
                    !== (int) $this->waste_organization_id
            )
        ) {
            $location = null;
        }

        return [
            'id' => (int) $this->id,

            'year' => $this->year === null
                ? null
                : (int) $this->year,

            'waste_organization_id' =>
                $organization?->id,

            'organization_name' =>
                $organization?->company_name
                ?? $organization?->name,

            'waste_organization_location_id' =>
                $location?->id,

            'location_name' =>
                $location?->name
                ?? $location?->location_name,

            'waste_type_id' =>
                $wasteType?->id,

            'waste_code' =>
                $wasteType?->waste_code,

            'waste_name' =>
                $wasteType?->name,

            'responsible_person' =>
                $this->responsible_person,

            'opening_date' =>
                $this->opening_date?->format('Y-m-d'),

            'closing_date' =>
                $this->closing_date?->format('Y-m-d'),

            'current_balance_kg' =>
                (float) $this->current_balance_kg,

            'is_closed' =>
                (bool) $this->is_closed,

            'notes' =>
                $this->notes,

            'entries_count' =>
                (int) ($this->entries_count ?? 0),
        ];
    }
}
