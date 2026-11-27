<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ObservationIndexRequest extends FormRequest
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
                Rule::in([
                    'Not started',
                    'In progress',
                    'Complete',
                ]),
            ],

            'observation_type' => [
                'nullable',
                Rule::in([
                    'Negative Observation',
                    'Near Miss',
                    'Positive Observation',
                ]),
            ],

            'priority' => [
                'nullable',
                'string',
                'max:50',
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
                    'incident_date',
                    'observation_type',
                    'priority',
                    'location',
                    'status',
                    'target_date',
                    'completed_at',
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
