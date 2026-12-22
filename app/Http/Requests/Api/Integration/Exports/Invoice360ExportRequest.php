<?php

namespace App\Http\Requests\Api\Integration\Exports;

/** Reporte de facturación: con refresh se vuelve a consultar en Siigo lo que ya estaba guardado. */
class Invoice360ExportRequest extends ExportRequest
{
    public function rules(): array
    {
        return [...parent::rules(), 'refresh' => ['nullable', 'boolean']];
    }
}
