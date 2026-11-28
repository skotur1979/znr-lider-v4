<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OntoEntryApiResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => (int) $this->id,

            'onto_record_id' =>
                (int) $this->onto_record_id,

            'entry_no' =>
                (int) $this->entry_no,

            'entry_date' =>
                $this->entry_date?->format('Y-m-d'),

            'entry_type' =>
                $this->entry_type,

            'input_kg' =>
                (float) $this->input_kg,

            'output_kg' =>
                (float) $this->output_kg,

            'balance_after_kg' =>
                (float) $this->balance_after_kg,

            'method' =>
                $this->method,

            'note' =>
                $this->note,
        ];
    }
}
