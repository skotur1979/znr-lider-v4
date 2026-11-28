<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class KpiIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        /*
         * Autorizacija je provedena
         * API middlewareom.
         */
        return true;
    }

    public function rules(): array
    {
        return [
            'month' => [
                'nullable',
                'integer',
                'between:1,12',
            ],

            'year' => [
                'nullable',
                'integer',
                'between:2000,2100',
            ],

            'search' => [
                'nullable',
                'string',
                'max:200',
            ],

            'category' => [
                'nullable',
                'string',
                'max:255',
            ],

            'calculation_type' => [
                'nullable',
                Rule::in([
                    'manual',
                    'automatic',
                    'formula',
                ]),
            ],

            'is_active' => [
                'nullable',
                'boolean',
            ],

            'show_on_dashboard' => [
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
                    'sort_order',
                    'name',
                    'category',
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
