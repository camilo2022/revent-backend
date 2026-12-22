<?php

namespace App\Http\Requests\Integration\SalesCompliance;

use Illuminate\Foundation\Http\FormRequest;

class AccumulatedRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Mes con el que se proyecta: tiene que ser anterior al mes que se mira
            'base' => ['nullable', 'date_format:Y-m', function ($attribute, $value, $fail) {
                if (is_string($this->input('date')) && $value >= substr($this->input('date'), 0, 7)) {
                    $fail('El mes de comparación tiene que ser anterior al mes que se mira.');
                }
            }],
            'stores' => ['nullable', 'regex:/^\d+(,\d+)*$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'date.*' => 'Elige una fecha válida, que no sea futura.',
            'base.date_format' => 'Elige un mes de comparación válido.',
        ];
    }
}
