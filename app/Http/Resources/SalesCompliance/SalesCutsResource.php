<?php

namespace App\Http\Resources\SalesCompliance;

use Illuminate\Http\Resources\Json\JsonResource;

class SalesCutsResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'cuts' => [
                'date' => $this['date'],
                'month' => $this['month'],
                'is_current' => $this['is_current'],
                'clock' => $this['clock'],
                'updated_at' => $this['updated_at'],
                'refresh_minutes' => config('siigo.sales_compliance.refresh_minutes'),
                'next_in' => $this['next_in'], // segundos para la siguiente actualización
                'complete' => $this['complete'],
                'cuts' => $this['cuts'],
                'options' => $this['options'],
                'stores' => $this['stores'],
                'total' => $this['total'],
                'sellers_complete' => $this['sellers_complete'],
                'prizes' => $this['prizes'],
                // Objeto: índice del corte (0, 1, ...) y 'month' para el mes completo
                'rankings' => (object) $this['rankings'],
            ]
        ];
    }
}
