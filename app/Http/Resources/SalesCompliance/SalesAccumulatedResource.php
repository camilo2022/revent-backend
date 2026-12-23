<?php

namespace App\Http\Resources\SalesCompliance;

use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Http\Resources\Json\JsonResource;

class SalesAccumulatedResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'accumulated' => [
                'date' => $this['date'],
                'month' => $this['month'],
                'day' => $this['day'],
                'days_in_month' => $this['days_in_month'],
                'is_today' => $this['is_today'],
                'clock' => $this['clock'],
                'updated_at' => $this['updated_at'],
                'refresh_minutes' => config('siigo.sales_compliance.refresh_minutes'),
                'next_in' => $this['next_in'], // segundos para la siguiente actualización
                'has_budget' => $this['has_budget'],
                'today_share' => $this['today_share'],
                'combined_share' => $this['combined_share'],
                'base' => $this['base'],
                // Meses con que se puede proyectar: los sincronizados, el más reciente primero
                'base_months' => array_reverse(array_keys(collect(app(SiigoSalesCacheService::class)->months())->sortKeys()->all())),
                'options' => $this['options'],
                'stores' => $this['stores'],
                'total' => $this['total'],
            ]
        ];
    }
}
