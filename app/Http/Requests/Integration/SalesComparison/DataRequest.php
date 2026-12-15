<?php

namespace App\Http\Requests\Integration\SalesComparison;

use Illuminate\Foundation\Http\FormRequest;

class DataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $month = ['date_format:Y-m', 'before_or_equal:' . now()->format('Y-m')];

        return [
            'month' => ['required', ...$month],
            // Mes con el que se compara, además del mismo mes del año anterior; vacío = solo el año anterior
            'base' => ['nullable', 'different:month', ...$month],
            // Día de corte: dentro del mes que se mira y no futuro
            'cut' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', function ($attribute, $value, $fail) {
                if (substr($value, 0, 7) !== $this->input('month')) {
                    $fail('El día de corte debe ser del mes que estás mirando.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return [
            'month.*' => 'Elige un mes válido, que no sea futuro.',
            'base.different' => 'Elige un mes distinto para comparar.',
            'base.*' => 'Elige un mes válido para comparar, que no sea futuro.',
            'cut.*' => 'Elige un día de corte válido, que no sea futuro.',
        ];
    }
}
