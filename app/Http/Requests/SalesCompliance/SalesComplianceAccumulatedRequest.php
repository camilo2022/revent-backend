<?php

namespace App\Http\Requests\SalesCompliance;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class SalesComplianceAccumulatedRequest extends FormRequest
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
            // Mes con el que se proyecta: tiene que ser anterior al mes que se mira
            'base' => ['nullable', 'date_format:Y-m', function ($attribute, $value, $fail) {
                if (is_string($value) && is_string($this->input('date')) && $value >= substr($this->input('date'), 0, 7)) {
                    $fail('El mes de comparación tiene que ser anterior al mes que se mira.');
                }
            }],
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
            'base.date_format' => 'El mes de comparación debe ir como AAAA-MM.',
            'array' => 'El campo debe ser una lista.',
            'integer' => 'El campo debe ser un número entero.',
        ];
    }

    public function attributes(): array
    {
        return [
            'date' => 'Fecha',
            'base' => 'Mes de comparación',
            'stores' => 'Tiendas',
        ];
    }

    /** @return int[] bodegas de Siigo elegidas en el filtro; vacío = todas */
    public function warehouses(): array
    {
        return array_map('intval', $this->input('stores') ?? []);
    }
}
