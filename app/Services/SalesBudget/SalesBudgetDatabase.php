<?php

namespace App\Services\SalesBudget;

use App\Models\StoreBudget;

/**
 * Presupuesto de la API: sale de la tabla store_budgets, con la misma estructura que entrega la caché de la web,
 * para que el tablero de cumplimiento haga los mismos cálculos en las dos.
 */
class SalesBudgetDatabase extends SalesBudgetStore
{
    public function get(string $month): ?array
    {
        $budgets = StoreBudget::with('store')->where('period', $month)->get()->filter(fn ($budget) => $budget->store?->siigo_warehouse_id);

        if ($budgets->isEmpty()) {
            return null;
        }

        return [
            'month' => $month,
            'saved_at' => $budgets->max('updated_at')->toDateTimeString(),
            'stores' => $budgets->mapWithKeys(fn (StoreBudget $budget) => [(int) $budget->store->siigo_warehouse_id => [
                'name' => $budget->store->name,
                'total' => $budget->value,
                'days' => array_map(fn ($amount) => ['amount' => $amount], $budget->amounts()),
            ]])->all(),
        ];
    }

    public function save(string $month, array $stores): void
    {
        throw new \LogicException('En la API el presupuesto se guarda por tienda con StoreBudget.');
    }

    public function months(): array
    {
        return StoreBudget::distinct()->orderByDesc('period')->pluck('period')->all();
    }
}
