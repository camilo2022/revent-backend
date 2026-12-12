<?php

namespace App\Http\Resources\SalesCompliance;

use Illuminate\Http\Resources\Json\JsonResource;

class SalesComplianceResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'compliance' => [
                'date' => $this['date'],
                'is_today' => $this['is_today'],
                'clock' => $this['clock'],
                'opens_at' => $this['opens_at'],
                'updated_at' => $this['updated_at'],
                'refresh_minutes' => config('siigo.sales_compliance.refresh_minutes'),
                'next_in' => $this['next_in'], // segundos para la siguiente actualización
                'has_budget' => $this['has_budget'],
                'cuts' => $this['cuts'],
                'color_ranges' => $this['color_ranges'],
                'options' => $this['options'],
                'stores' => $this['stores'],
                'total' => $this['total'],
                'last_week' => $this['last_week'],
            ]
        ];
    }
}
