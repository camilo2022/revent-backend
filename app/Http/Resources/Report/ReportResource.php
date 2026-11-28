<?php

namespace App\Http\Resources\Report;

use App\Services\ReportService;
use Illuminate\Http\Resources\Json\JsonResource;

class ReportResource extends JsonResource
{
    /** Definición pública del reporte: nombre, grupos de campos y filtros (sin el modelo interno). Con contexto elegido suma sus campos. */
    public static function map($report, $contextId = null): array
    {
        // En la colección cada reporte llega envuelto en este resource
        $report = $report instanceof JsonResource ? $report->resource : $report;
        $context = $report->settings->context ?? null;

        return [
            'id' => $report->id,
            'name' => $report->name,
            'description' => $report->description,
            'fields' => app(ReportService::class)->groups($report, $contextId),
            // Filtro obligatorio del que salen columnas extra (ej. el tipo de solicitud) con sus opciones
            'context' => $context ? [
                'label' => $context->label,
                'options' => $context->model::orderBy('name')->get(['id', 'name'])->map(fn ($record) => ['value' => $record->id, 'label' => $record->name])->values(),
            ] : null,
            'filters' => $report->settings->filters ?? new \stdClass(),
            'pivot' => isset($report->settings->pivot) ? ['label' => $report->settings->pivot->label ?? 'Tallas en horizontal'] : null,
            'created_at' => $report->created_at,
            'updated_at' => $report->updated_at,
            'deleted_at' => $report->deleted_at,
        ];
    }
}
