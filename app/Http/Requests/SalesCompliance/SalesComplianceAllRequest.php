<?php

namespace App\Http\Requests\SalesCompliance;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class SalesComplianceAllRequest extends FormRequest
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
        return [
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            // Día con que se compara en vez del mismo día de la semana pasada
            'compare' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'different:date'],
            'stores' => ['nullable', 'array'],
            'stores.*' => ['integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'date.date_format' => 'La fecha debe ir como AAAA-MM-DD.',
            'date.before_or_equal' => 'La fecha no puede ser futura.',
            'compare.date_format' => 'La fecha de comparación debe ir como AAAA-MM-DD.',
            'compare.before_or_equal' => 'La fecha de comparación no puede ser futura.',
            'compare.different' => 'La fecha de comparación debe ser distinta a la fecha.',
            'array' => 'El campo debe ser una lista.',
            'integer' => 'El campo debe ser un número entero.',
        ];
    }

    public function attributes(): array
    {
        return [
            'date' => 'Fecha',
            'compare' => 'Fecha de comparación',
            'stores' => 'Tiendas',
        ];
    }

    /** @return int[] bodegas de Siigo elegidas en el filtro; vacío = todas */
    public function warehouses(): array
    {
        return array_map('intval', $this->input('stores') ?? []);
    }
}
