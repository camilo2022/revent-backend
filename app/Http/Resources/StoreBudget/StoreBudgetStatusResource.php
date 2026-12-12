<?php

namespace App\Http\Resources\StoreBudget;

use Illuminate\Http\Resources\Json\JsonResource;

class StoreBudgetStatusResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'status' => [
                'period' => $this['period'],
                'base_period' => $this['base_period'],
                'synced' => $this['synced'],
                'closed' => $this['closed'],
                'job' => $this['job'],
                'loaded' => $this['loaded'],
            ]
        ];
    }
}
