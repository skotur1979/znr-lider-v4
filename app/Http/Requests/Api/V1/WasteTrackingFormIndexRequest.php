<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WasteTrackingFormIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => [
                'nullable',
                'string',
                'max:200',
            ],

            'status' => [
                'nullable',
                Rule::in(['draft', 'locked']),
            ],

            'form_version' => [
                'nullable',
                'string',
                'max:100',
            ],

            'onto_record_id' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'year' => [
                'nullable',
                'integer',
                'between:2020,2100',
            ],

            'date_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'date_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:date_from',
            ],

            'per_page' => [
                'nullable',
                'integer',
                'min:1',
                'max:100',
            ],

            'page' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'sort' => [
                'nullable',
                Rule::in([
                    'handover_date',
                    'document_number',
                    'quantity_kg',
                    'status',
                    'created_at',
                ]),
            ],

            'direction' => [
                'nullable',
                Rule::in(['asc', 'desc']),
            ],
        ];
    }
}
