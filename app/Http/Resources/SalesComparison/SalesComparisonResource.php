<?php

namespace App\Http\Resources\SalesComparison;

use Illuminate\Http\Resources\Json\JsonResource;

class SalesComparisonResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'comparison' => [
                'month' => $this['month'],
                'cut' => $this['cut'],
                'cut_day' => $this['cut_day'],
                'is_today' => $this['is_today'],
                'clock' => $this['clock'],
                'updated_at' => $this['updated_at'],
                'periods' => $this['periods'], // current, previous (null si no se compara con otro mes) y last_year
                'stores' => $this['stores'],
                'total' => $this['total'],
            ]
        ];
    }
}
