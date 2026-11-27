<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ObservationApiResource extends JsonResource
{
    public function toArray(
        Request $request
    ): array {
        return [
            'id' =>
                (int) $this->id,

            'source' =>
                $this->source,

            'incident_date' =>
                $this->incident_date?->format(
                    'Y-m-d'
                ),

            'observation_type' =>
                $this->observation_type,

            'priority' =>
                $this->priority,

            'location' =>
                $this->location,

            'item' =>
                $this->item,

            'potential_incident_type' =>
                $this->potential_incident_type,

            'action' =>
                $this->action,

            'responsible' =>
                $this->responsible,

            'target_date' =>
                $this->target_date?->format(
                    'Y-m-d'
                ),

            'status' =>
                $this->status,

            'completed_at' =>
                $this->completed_at?->toIso8601String(),
        ];
    }
}
