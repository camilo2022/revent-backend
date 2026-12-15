<?php

namespace App\Http\Requests\SalesComparison;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class SalesComparisonAllRequest extends FormRequest
{
    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Error de validación.',
            'attributes' => $this->attributes(),
            'errors' => $validator->errors()
        ], 422));
    }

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
            // Día de corte dentro del mes; vacío = hoy si es el mes en curso, si no el último día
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
            'required' => 'El campo es requerido.',
            'date_format' => 'El campo no tiene el formato correcto.',
            'before_or_equal' => 'El campo no puede ser futuro.',
            'different' => 'Elige un mes distinto para comparar.',
        ];
    }

    public function attributes(): array
    {
        return [
            'month' => 'Mes',
            'base' => 'Mes a comparar',
            'cut' => 'Día de corte',
        ];
    }
}
