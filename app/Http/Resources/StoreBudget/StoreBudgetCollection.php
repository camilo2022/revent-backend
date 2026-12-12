<?php

namespace App\Http\Resources\StoreBudget;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\ResourceCollection;

class StoreBudgetCollection extends ResourceCollection
{
    public function toArray($request)
    {
        return [
            'budgets' => $this->collection->map(function ($budget) {
                return [
                    'id' => $budget->id,
                    'store_id' => $budget->store_id,
                    'period' => $budget->period,
                    'value' => $budget->value,
                    'created_at' => $this->formatDate($budget->created_at),
                    'updated_at' => $this->formatDate($budget->updated_at),
                ];
            }),
            'meta' => [
                'pagination' => $this->paginationMeta(),
            ],
        ];
    }

    protected function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }

    protected function paginationMeta()
    {
        return [
            'total' => $this->total(),
            'count' => $this->count(),
            'per_page' => $this->perPage(),
            'current_page' => $this->currentPage(),
            'total_pages' => $this->lastPage(),
        ];
    }
}
