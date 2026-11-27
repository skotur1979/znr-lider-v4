<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MachineApiResource extends JsonResource
{
    public function toArray(
        Request $request
    ): array {
        return [
            'id' =>
                (int) $this->id,

            'name' =>
                $this->name,

            'manufacturer' =>
                $this->manufacturer,

            'factory_number' =>
                $this->factory_number,

            'inventory_number' =>
                $this->inventory_number,

            'location' =>
                $this->location,

            'examination_valid_from' =>
                $this
                    ->examination_valid_from
                    ?->format('Y-m-d'),

            'examination_valid_until' =>
                $this
                    ->examination_valid_until
                    ?->format('Y-m-d'),

            'examined_by' =>
                $this->examined_by,

            'report_number' =>
                $this->report_number,
        ];
    }
}
