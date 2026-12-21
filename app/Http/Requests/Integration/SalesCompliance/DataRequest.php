<?php

namespace App\Http\Requests\Integration\SalesCompliance;

use Illuminate\Foundation\Http\FormRequest;

class DataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'compare' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'different:date'],
            'stores' => ['nullable', 'regex:/^\d+(,\d+)*$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.*' => 'Elige una fecha válida, que no sea futura.',
            'compare.*' => 'Elige una fecha de comparación válida, distinta del día consultado y que no sea futura.',
        ];
    }
}
