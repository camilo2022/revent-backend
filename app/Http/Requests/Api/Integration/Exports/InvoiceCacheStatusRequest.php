<?php

namespace App\Http\Requests\Api\Integration\Exports;

use App\Http\Requests\Api\Integration\IntegrationRequest;

/** Periodo del reporte de facturación (mes o rango) para saber qué tanto ya está guardado. Mismas reglas que la web. */
class InvoiceCacheStatusRequest extends IntegrationRequest
{
    public function rules(): array
    {
        return [
            'month' => ['nullable', 'date_format:Y-m'],
            'created_start' => ['nullable', 'date', 'required_with:created_end'],
            'created_end' => ['nullable', 'date', 'required_with:created_start', 'after_or_equal:created_start'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'required_with' => 'Es obligatorio cuando se indica el otro extremo del rango.',
            'after_or_equal' => 'Debe ser igual o posterior a la fecha inicial.',
        ];
    }

    public function attributes(): array
    {
        return [
            ...parent::attributes(),
            'month' => 'Mes',
            'created_start' => 'Fecha inicial',
            'created_end' => 'Fecha final',
        ];
    }
}
