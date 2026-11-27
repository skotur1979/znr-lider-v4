<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MiscellaneousIndexRequest extends FormRequest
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

            'category_id' => [
                'nullable',
                'integer',
                'min:1',
            ],

            'due_from' => [
                'nullable',
                'date_format:Y-m-d',
            ],

            'due_to' => [
                'nullable',
                'date_format:Y-m-d',
                'after_or_equal:due_from',
            ],

            'expiry_status' => [
                'nullable',
                Rule::in([
                    'expired',
                    'soon',
                    'valid',
                ]),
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
                    'name',
                    'examiner',
                    'report_number',
                    'examination_valid_from',
                    'examination_valid_until',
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
