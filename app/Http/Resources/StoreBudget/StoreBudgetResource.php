<?php

namespace App\Http\Resources\StoreBudget;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class StoreBudgetResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'budget' => [
                'id' => $this->id,
                'store_id' => $this->store_id,
                'period' => $this->period,
                'value' => $this->value,
                'days' => $this->days(),
                'created_at' => $this->formatDate($this->created_at),
                'updated_at' => $this->formatDate($this->updated_at),
                'store' => $this->store ? ['id' => $this->store->id, 'name' => $this->store->name, 'siigo_warehouse_id' => $this->store->siigo_warehouse_id] : null,
            ]
        ];
    }

    /** Cada día con su porcentaje y los pesos que le tocan. */
    protected function days(): array
    {
        return collect($this->amounts())
            ->map(fn ($amount, $date) => [
                'date' => $date,
                'day' => Carbon::parse($date)->locale('es')->dayName,
                'percent' => round($this->settings['days'][$date], 4),
                'value' => $amount,
            ])
            ->values()
            ->all();
    }

    protected function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
