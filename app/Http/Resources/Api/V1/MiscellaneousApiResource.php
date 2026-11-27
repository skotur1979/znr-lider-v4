<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MiscellaneousApiResource extends JsonResource
{
    public function toArray(
        Request $request
    ): array {
        /*
         * Kategorija mora pripadati istoj organizaciji
         * kao i poslovni zapis.
         *
         * Strani ili nepostojeći podaci o kategoriji
         * neće biti izloženi kroz API.
         */
        $category = $this->resource
            ->relationLoaded('category')
                ? $this->resource->getRelation('category')
                : null;

        $validCategory = $category !== null
            && $this->user_id !== null
            && (int) $category->user_id
                === (int) $this->user_id;

        return [
            'id' =>
                (int) $this->id,

            'name' =>
                $this->name,

            'category_id' =>
                $validCategory
                    ? (int) $category->id
                    : null,

            'category_name' =>
                $validCategory
                    ? $category->name
                    : null,

            'examiner' =>
                $this->examiner,

            'report_number' =>
                $this->report_number,

            'examination_valid_from' =>
                $this->examination_valid_from
                    ?->format('Y-m-d'),

            'examination_valid_until' =>
                $this->examination_valid_until
                    ?->format('Y-m-d'),

            'remark' =>
                $this->remark,
        ];
    }
}
