<?php

namespace App\Services\SalesBudget;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Presupuesto de ventas por mes, en la caché de la base de datos. Como un cache:clear lo borraría, se deja una copia
 * en disco y se recupera sola la próxima vez que se necesite.
 *
 * Estructura: ['month' => '2027-01', 'saved_at' => ..., 'stores' => [id => ['name', 'total', 'saved_at', 'days' => [Y-m-d => ['percent', 'amount']]]]]
 */
class SalesBudgetStore
{
    private const PREFIX = 'SIIGO:SALES-BUDGET:';
    private const DISK = 'local';
    private const PATH = 'siigo/presupuestos';

    public function get(string $month): ?array
    {
        $cache = Cache::store(config('siigo.sales_compliance.budget_store'));

        if ($budget = $cache->get(self::PREFIX . $month)) {
            return $budget;
        }

        $copy = Storage::disk(self::DISK)->get($this->path($month));
        $budget = $copy ? json_decode($copy, true) : null;

        if ($budget) {
            $cache->forever(self::PREFIX . $month, $budget);
        }

        return $budget;
    }

    /** Guarda las tiendas recibidas; las demás del mes quedan como estaban, porque cada tienda se puede cargar por separado. */
    public function save(string $month, array $stores): void
    {
        $cache = Cache::store(config('siigo.sales_compliance.budget_store'));

        // Dos personas pueden estar cargando tiendas distintas del mismo mes al tiempo
        $cache->lock(self::PREFIX . "{$month}:LOCK", 30)->block(15, function () use ($cache, $month, $stores) {
            $savedAt = now()->toDateTimeString();
            $stores = array_map(fn ($store) => $store + ['saved_at' => $savedAt], $stores);
            $budget = ['month' => $month, 'saved_at' => $savedAt, 'stores' => $stores + ($this->get($month)['stores'] ?? [])];

            Storage::disk(self::DISK)->put($this->path($month), json_encode($budget, JSON_UNESCAPED_UNICODE));
            $cache->forever(self::PREFIX . $month, $budget);
        });
    }

    /** Meses con presupuesto cargado, del más reciente al más antiguo. */
    public function months(): array
    {
        return collect(Storage::disk(self::DISK)->files(self::PATH))
            ->map(fn ($file) => pathinfo($file, PATHINFO_FILENAME))
            ->sortDesc()
            ->values()
            ->all();
    }

    private function path(string $month): string
    {
        return self::PATH . "/{$month}.json";
    }
}
