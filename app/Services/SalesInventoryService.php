<?php

namespace App\Services;

use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoInventoryReportService;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use App\Services\Siigo\SiigoProductModels;
use App\Services\Siigo\SiigoReportService;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Ventas contra inventario: con las mismas unidades que hoy hay en la tienda, cuántas deberían ser de cada categoría
 * (el modelo del producto en Siigo) y talla para que el inventario tenga la proporción de lo que se vende.
 *
 *   debería tener = inventario total de la tienda × (unidades vendidas de la categoría y talla ÷ unidades vendidas)
 *
 * Lo vendido es neto (menos devoluciones) y sale de la bodega del producto, que es de donde baja el inventario.
 */
class SalesInventoryService
{
    private const STOCK_KEY = 'SIIGO:SALES:PRODUCT-STOCK';

    /** Si Siigo se cae se muestra el último inventario que se trajo, con su hora. */
    private const STOCK_TTL_DAYS = 7;

    private ?string $token = null;

    public function __construct(
        private SiigoClient $client,
        private SiigoSalesCacheService $sales,
        private SiigoInvoiceDocumentsCache $documents,
        private SiigoSalesWarehousesService $warehouses,
        private SiigoInventoryReportService $report,
        private SiigoReportService $reports,
        private SiigoProductModels $models
    ) {
    }

    /**
     * @param bool $refresh false = responde de inmediato con lo guardado, aunque no esté al día (fresh dice si lo está);
     *                      solo consulta Siigo lo que nunca se ha guardado
     */
    public function board(?int $store, int $days, bool $refresh = true): array
    {
        $stores = $this->warehouses->all();
        $store = isset($stores[$store]) ? $store : null;
        $stock = $this->stock($refresh);
        [$sold, $firstSale, $salesAt, $salesFresh] = $this->sold($days, $refresh);
        $sold = array_map(fn ($products) => $this->byCategory($products), array_intersect_key($sold, $stores));
        $units = array_map(fn ($products) => $this->byCategory($products), array_intersect_key($stock['units'], $stores));

        $selected = $store ? [$store => true] : $stores;
        $board = $this->compare(
            $this->sum(array_intersect_key($units, $selected)),
            $this->sum(array_intersect_key($sold, $selected)),
            $store ? $this->activeDays($firstSale[$store] ?? null, $days) : $days
        );

        // Cada tienda con su propia proporción: qué le falta y qué le sobra de cada categoría
        $byStore = [];

        foreach ($stores as $id => $name) {
            if (empty($units[$id]) && empty($sold[$id])) {
                continue;
            }

            $row = $this->compare($units[$id] ?? [], $sold[$id] ?? [], $this->activeDays($firstSale[$id] ?? null, $days));
            $byStore[] = ['id' => $id, 'name' => $name] + $row['total'] + [
                'categories' => collect($row['categories'])->mapWithKeys(fn ($category) => [$category['code'] => array_diff_key($category, ['sizes' => 1])])->all(),
            ];
        }

        return $board + [
            'store' => $store,
            'days' => $days,
            'stores' => $byStore,
            'sales_updated_at' => $salesAt,
            'stock_updated_at' => $stock['updated_at'],
            'stock_stale' => $stock['stale'],
            'fresh' => $salesFresh && $this->isFresh($stock),
        ];
    }

    /* ----------------------------------------------------------------- Cálculo */

    /**
     * @param array<string,array<string,int>> $stock [categoría => [talla => unidades]]
     * @param array<string,array<string,int>> $sold
     */
    private function compare(array $stock, array $sold, int $days): array
    {
        $cells = [];

        foreach ([$stock, $sold] as $index => $source) {
            foreach ($source as $category => $sizes) {
                foreach ($sizes as $size => $quantity) {
                    $cells["{$category}|{$size}"] ??= [0, 0];
                    // Más devoluciones que ventas (o un saldo negativo en Siigo) cuenta como cero
                    $cells["{$category}|{$size}"][$index] = max(0, $quantity);
                }
            }
        }

        $cells = array_filter($cells, fn ($cell) => $cell[0] || $cell[1]);
        $totalStock = array_sum(array_column($cells, 0));
        $totalSold = array_sum(array_column($cells, 1));
        $target = $this->distribute(array_map(fn ($cell) => $cell[1], $cells), $totalStock);
        $categories = [];

        foreach ($cells as $key => [$have, $units]) {
            [$category, $size] = explode('|', $key, 2);
            $categories[$category][$size] = $this->row($have, $units, $target[$key] ?? null, $totalStock, $totalSold, $days);
        }

        $rows = [];

        foreach ($categories as $code => $sizes) {
            ksort($sizes, SORT_NATURAL);
            $have = array_sum(array_column($sizes, 'stock'));
            $units = array_sum(array_column($sizes, 'sold'));
            $rows[] = [
                'code' => (string) $code,
                'name' => (string) $code,
            ] + $this->row($have, $units, $totalSold ? array_sum(array_column($sizes, 'target')) : null, $totalStock, $totalSold, $days) + [
                'sizes' => array_map(fn ($size, $row) => ['size' => (string) $size] + $row, array_keys($sizes), $sizes),
            ];
        }

        usort($rows, fn ($a, $b) => [$b['sold'], $b['stock']] <=> [$a['sold'], $a['stock']]);

        return [
            'total' => [
                'stock' => $totalStock,
                'sold' => $totalSold,
                'coverage' => $this->coverage($totalStock, $totalSold, $days),
                // Unidades que hoy están en categorías o tallas que se venden menos: las mismas que faltan en las otras
                'missing' => array_sum(array_map(fn ($category) => array_sum(array_map(fn ($size) => max(0, -($size['difference'] ?? 0)), $category['sizes'])), $rows)),
            ],
            'categories' => $rows,
        ];
    }

    private function row(int $stock, int $sold, ?int $target, int $totalStock, int $totalSold, int $days): array
    {
        return [
            'stock' => $stock,
            'sold' => $sold,
            'target' => $target,
            'difference' => $target === null ? null : $stock - $target,
            'stock_share' => $totalStock ? round($stock / $totalStock * 100, 1) : 0,
            'sold_share' => $totalSold ? round($sold / $totalSold * 100, 1) : 0,
            'coverage' => $this->coverage($stock, $sold, $days),
        ];
    }

    /** Días que dura el inventario al ritmo de venta del periodo (null si no se vendió). */
    private function coverage(int $stock, int $sold, int $days): ?int
    {
        return $sold > 0 ? (int) round($stock / ($sold / $days)) : null;
    }

    /**
     * Reparte las unidades según el peso de cada una, en enteros que suman exactamente el total.
     *
     * @return array<string,int> vacío si no hay ventas con qué repartir
     */
    private function distribute(array $weights, int $total): array
    {
        $sum = array_sum($weights);

        if (!$sum) {
            return [];
        }

        $exact = array_map(fn ($weight) => $total * $weight / $sum, $weights);
        $result = array_map(fn ($value) => (int) floor($value), $exact);
        $rest = array_map(fn ($value) => $value - floor($value), $exact);
        arsort($rest);

        foreach (array_slice(array_keys($rest), 0, $total - array_sum($result)) as $key) {
            $result[$key]++;
        }

        return $result;
    }

    /**
     * Unidades por categoría (el modelo de cada producto en Siigo) y talla.
     *
     * @param array<string,int> $products [código|tipo|talla => unidades]
     * @return array<string,array<string,int>>
     */
    private function byCategory(array $products): array
    {
        $units = [];

        foreach ($products as $product => $quantity) {
            [$code, $type, $size] = explode('|', $product, 3);
            $category = $this->models->of($code, $type);
            $units[$category][$size] = ($units[$category][$size] ?? 0) + $quantity;
        }

        return $units;
    }

    /** Suma las unidades de varias tiendas. */
    private function sum(array $byStore): array
    {
        $total = [];

        foreach ($byStore as $categories) {
            foreach ($categories as $category => $sizes) {
                foreach ($sizes as $size => $quantity) {
                    $total[$category][$size] = ($total[$category][$size] ?? 0) + $quantity;
                }
            }
        }

        return $total;
    }

    /** Una tienda que abrió dentro del periodo se mide desde su primera venta. */
    private function activeDays(?string $firstSale, int $days): int
    {
        return $firstSale ? min($days, (int) Carbon::parse($firstSale)->diffInDays(now()->startOfDay()) + 1) : $days;
    }

    /* ----------------------------------------------------------------- Unidades vendidas */

    /** @return array{0:array,1:array<int,string>,2:?string,3:bool} [unidades por bodega y producto, primer día con venta de cada bodega, hora de los datos de hoy, si todo está al día] */
    private function sold(int $days, bool $refresh): array
    {
        $moved = config('siigo.sales_compliance.moved_warehouses');
        $sold = [];
        $first = [];
        $updatedAt = null;
        $fresh = true;

        for ($day = now()->startOfDay()->subDays($days - 1); $day->lte(now()); $day->addDay()) {
            $date = $day->toDateString();
            $data = $this->unitsOfDay($date, $refresh);
            $fresh = $fresh && ($date === now()->toDateString() ? $this->isFresh($data) : $this->isClosed($date, $data));
            $updatedAt = $data['updated_at'];

            foreach ($data['units'] as $warehouse => $products) {
                $warehouse = $moved[$warehouse] ?? $warehouse;
                $first[$warehouse] ??= $date;

                foreach ($products as $product => $quantity) {
                    $sold[$warehouse][$product] = ($sold[$warehouse][$product] ?? 0) + $quantity;
                }
            }
        }

        return [$sold, $first, $updatedAt, $fresh];
    }

    /** Un día queda cerrado cuando se leyó después de terminar. */
    private function isClosed(string $date, array $stored): bool
    {
        return Carbon::parse($stored['updated_at'])->gt(Carbon::parse($date)->endOfDay());
    }

    private function unitsOfDay(string $date, bool $refresh): array
    {
        if (!$refresh && ($stored = $this->sales->storedUnits($date))) {
            return $stored;
        }

        $isToday = $date === now()->toDateString();

        // Las ventas de hoy se renuevan cada cinco minutos con la misma consulta del tablero de cumplimiento
        if ($isToday) {
            $this->sales->day($date);
        }

        $stored = $this->sales->storedUnits($date);

        if ($stored && ($isToday || $this->isClosed($date, $stored))) {
            return $stored;
        }

        // Días de antes de que se guardaran las unidades: salen de las facturas ya guardadas, o de Siigo si no están
        $startedAt = now()->toDateTimeString();
        $documents = [];
        // Un solo inicio de sesión para todos los días que falten: Siigo limita las consultas por minuto
        $token = $this->token ??= $this->client->token();

        foreach (SiigoInvoiceDocumentsCache::TYPES as $type) {
            foreach ($this->documents->documents($type, "{$date} 00:00:00", "{$date} 23:59:59", $token) as $document) {
                $documents[] = $this->sales->summarize($document, $type === 'credit_notes');
            }
        }

        return $this->sales->storeUnits($date, $documents, $startedAt);
    }

    /* ----------------------------------------------------------------- Inventario */

    /**
     * Existencias de todas las bodegas en una sola consulta (unos 30 segundos), compartida entre quienes miran el tablero.
     * Con Siigo caído queda la última que se trajo.
     *
     * @return array{updated_at:string,units:array,stale:bool}
     */
    private function stock(bool $refresh): array
    {
        $saved = $this->store()->get(self::STOCK_KEY);

        if ($this->isFresh($saved) || ($saved && !$refresh)) {
            return $saved + ['stale' => false];
        }

        $lock = $this->store()->lock(self::STOCK_KEY . ':LOCK', 300);

        try {
            $lock->block($saved ? 1 : 120);
        } catch (LockTimeoutException $e) {
            // Otra persona ya lo está consultando: mientras tanto se muestra el anterior
            return $saved ? $saved + ['stale' => false] : throw $e;
        }

        try {
            $saved = $this->store()->get(self::STOCK_KEY);

            if ($this->isFresh($saved)) {
                return $saved + ['stale' => false];
            }

            $data = ['updated_at' => now()->toDateTimeString(), 'units' => $this->fetchStock()];
            $this->store()->put(self::STOCK_KEY, $data, now()->addDays(self::STOCK_TTL_DAYS));

            return $data + ['stale' => false];
        } catch (\Throwable $e) {
            if (!$saved) {
                throw $e;
            }

            report($e);

            return $saved + ['stale' => true];
        } finally {
            $lock->release();
        }
    }

    private function isFresh(?array $saved): bool
    {
        return $saved && Carbon::parse($saved['updated_at'])->gt(now()->subMinutes(config('siigo.sales_inventory.refresh_minutes')));
    }

    private function fetchStock(): array
    {
        // -1 = todas las bodegas
        $rows = $this->reports->table($this->report->stockBody(-1), 'Error consultando inventario: ');

        // Todas las bodegas en cero no existe: es Siigo respondiendo vacío
        if (!$rows) {
            throw new \RuntimeException('Siigo respondió el inventario vacío.');
        }

        $excluded = config('siigo.invoices.excluded_product_codes');
        $units = [];

        foreach ($rows as $row) {
            $product = SiigoSalesCacheService::productKey((string) ($row['Code'] ?? ''), (string) ($row['Description'] ?? ''));

            if (!$product || in_array($row['Code'], $excluded, true)) {
                continue;
            }

            $warehouse = (int) ($row['productwarehousecode'] ?? 0);
            $units[$warehouse][$product] = ($units[$warehouse][$product] ?? 0) + (int) round((float) ($row['QuantityBalance'] ?? 0));
        }

        return $units;
    }

    private function store(): Repository
    {
        return Cache::store(config('siigo.sales_compliance.sales_store'));
    }
}
