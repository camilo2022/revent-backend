<?php

namespace App\Http\Requests\Integration\SalesCompliance;

use Illuminate\Foundation\Http\FormRequest;

class CutsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'stores' => ['nullable', 'regex:/^\d+(,\d+)*$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.*' => 'Elige una fecha válida, que no sea futura.',
        ];
    }
}
