<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class FireIndexRequest extends FormRequest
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

            'type' => [
                'nullable',
                'string',
                'max:255',
            ],

            'service_due_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'service_due_to' => [
                'nullable',
                'date_format:Y-m-d',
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
                    'place',
                    'type',
                    'factory_number_year_of_production',
                    'serial_label_number',
                    'examination_valid_from',
                    'examination_valid_until',
                    'regular_examination_valid_from',
                    'service',
                    'created_at',
                ]),
            ],

            'direction' => [
                'nullable',
                Rule::in([
                    'asc',
                    'desc',
                ]),
            ],
        ];
    }
}
