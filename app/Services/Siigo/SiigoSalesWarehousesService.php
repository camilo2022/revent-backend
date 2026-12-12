<?php

namespace App\Services\Siigo;

use Illuminate\Support\Facades\Cache;

/**
 * Bodegas que son tiendas para el presupuesto y el tablero de ventas: todas las de Siigo menos las de tránsito
 * y las excluidas en config('siigo.sales_compliance'). Una tienda nueva aparece sola.
 */
class SiigoSalesWarehousesService
{
    private const CACHE_KEY = 'SIIGO:SALES:WAREHOUSES';

    public function __construct(private SiigoCatalogService $catalog)
    {
    }

    /** Como se muestra la tienda en las pantallas y en el Excel: "3 - ALEGRA". */
    public static function label(int $id, string $name): string
    {
        return "{$id} - {$name}";
    }

    /** @return array<int,string> id de bodega => nombre, en orden alfabético */
    public function all(): array
    {
        return Cache::store(config('siigo.sales_compliance.sales_store'))->remember(self::CACHE_KEY, now()->addHours(12), function () {
            $excluded = config('siigo.sales_compliance.excluded_warehouses');
            $prefix = config('siigo.sales_compliance.excluded_prefix');

            return collect($this->catalog->warehouses())
                ->reject(fn ($warehouse) => in_array((int) $warehouse['id'], $excluded, true)
                    || str_starts_with(mb_strtoupper(trim($warehouse['name'])), $prefix))
                ->mapWithKeys(fn ($warehouse) => [(int) $warehouse['id'] => trim($warehouse['name'])])
                ->sort()
                ->all();
        });
    }
}
