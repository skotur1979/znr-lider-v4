<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class OntoRecordIndexRequest extends FormRequest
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

            'year' => [
                'nullable',
                'integer',
                'between:2020,2100',
            ],

            'waste_organization_id' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'waste_organization_location_id' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'waste_type_id' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'is_closed' => [
                'nullable',
                'boolean',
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
                    'year',
                    'opening_date',
                    'closing_date',
                    'current_balance_kg',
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
