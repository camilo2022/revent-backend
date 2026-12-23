<?php

namespace App\Http\Resources\Api\Integration\Exports;

use Illuminate\Http\Resources\Json\JsonResource;

/** Qué tanto del periodo del reporte de facturación ya está guardado (días, faltantes y catálogos). */
class InvoiceCacheStatusResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'cache' => [
                'days' => $this['days'],
                'cached' => $this['cached'],
                'missing' => $this['missing'],
                'includes_today' => $this['includes_today'], // hoy nunca queda guardado
                'always_fetched' => $this['always_fetched'], // días recientes que se consultan aunque estén guardados
                'catalogs' => $this['catalogs'],
                'catalog_hours' => $this['catalog_hours'],
                'recent_days' => $this['recent_days'],
            ]
        ];
    }
}
