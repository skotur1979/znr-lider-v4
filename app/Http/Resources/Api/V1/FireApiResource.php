<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FireApiResource extends JsonResource
{
    public function toArray(
        Request $request
    ): array {
        return [
            'id' =>
                (int) $this->id,

            'place' =>
                $this->place,

            'type' =>
                $this->type,

            'factory_number_year_of_production' =>
                $this->factory_number_year_of_production,

            'serial_label_number' =>
                $this->serial_label_number,

            'examination_valid_from' =>
                $this->examination_valid_from
                    ?->format('Y-m-d'),

            'examination_valid_until' =>
                $this->examination_valid_until
                    ?->format('Y-m-d'),

            'regular_examination_valid_from' =>
                $this->regular_examination_valid_from
                    ?->format('Y-m-d'),

            'regular_examination_valid_until' =>
                $this->regular_examination_valid_until
                    ?->format('Y-m-d'),

            'service' =>
                $this->service,

            'visible' =>
                $this->visible,

            'remark' =>
                $this->remark,

            'action' =>
                $this->action,
        ];
    }
}
