<?php

namespace App\Services\Siigo;

use Carbon\Carbon;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Ventas netas de Siigo (facturas con IVA menos notas crédito) por día, hora y bodega.
 *
 * Se guardan en la caché de ARCHIVOS, aparte de la caché de la base de datos: un mes cerrado se consulta una sola vez
 * y un cache:clear normal no lo borra. Solo se guarda hora, bodega, valor y tipo; nada del cliente.
 *
 * Cada movimiento es [hora H:i:s, id de bodega, valor (negativo si es nota crédito), facturas (1 o 0), centro de costo,
 * fecha del documento (Y-m-d, o null si es la misma del día en que se creó), productos de la factura (0 en notas crédito),
 * valor 360 de la factura (0 si no califica; ver score360()), id del vendedor en Siigo (0 si no tiene)].
 * Los movimientos se guardan por día de creación; el comparativo los vuelve a agrupar por fecha del documento, como el reporte
 * de Siigo. Los guardados antes de 2026-12-16 no traen el centro de costo, ni los de antes de 2026-12-22 la fecha del
 * documento ni los productos.
 */
class SiigoSalesCacheService
{
    private const MONTH_PREFIX = 'SIIGO:SALES:MONTH:';
    private const MONTHS_KEY = 'SIIGO:SALES:MONTHS';
    private const DAY_PREFIX = 'SIIGO:SALES:DAY:';
    private const UNITS_PREFIX = 'SIIGO:SALES:PRODUCT-UNITS:';

    /** Los días sueltos deben durar hasta que se cierre su mes. */
    private const DAY_TTL_DAYS = 70;

    /** Si hoy Siigo no trae ninguna venta, se vuelve a consultar pasado este tiempo en vez de esperar al siguiente corte de actualización. */
    private const EMPTY_RECHECK_SECONDS = 60;

    public function __construct(private SiigoClient $client)
    {
    }

    /* ----------------------------------------------------------------- Mes cerrado */

    public function hasMonth(string $month): bool
    {
        return $this->store()->has(self::MONTH_PREFIX . $month);
    }

    /** @return array<string,array{saved_at:string,total:float}> meses sincronizados */
    public function months(): array
    {
        return $this->store()->get(self::MONTHS_KEY, []);
    }

    /** @return array<string,array<int,array{0:string,1:int,2:float,3:int,4?:int,5?:?string,6?:int}>> movimientos por fecha de creación (Y-m-d) */
    public function month(string $month): array
    {
        return $this->store()->get(self::MONTH_PREFIX . $month)['days'] ?? [];
    }

    /** Fecha y hora en que se consultó el mes (null si no está guardado). */
    public function monthSavedAt(string $month): ?string
    {
        return $this->store()->get(self::MONTH_PREFIX . $month)['saved_at'] ?? null;
    }

    /**
     * Consulta en Siigo todo el mes, día por día, y lo guarda. Solo reemplaza lo guardado si se pudo traer completo.
     *
     * @param callable|null $progress fn (int $day, int $days): void
     */
    public function refreshMonth(string $month, ?callable $progress = null, bool $force = false): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);

        if ($start->copy()->endOfMonth()->isFuture()) {
            throw new \InvalidArgumentException("El mes {$month} todavía no ha terminado.");
        }

        $days = [];

        for ($day = 1; $day <= $start->daysInMonth; $day++) {
            $date = $start->copy()->day($day)->toDateString();
            // Un día que ya se guardó completo no se vuelve a consultar (salvo al forzar)
            $days[$date] = (!$force ? $this->closedDay($date) : null) ?? $this->fetchDay($date);

            if ($progress) {
                $progress($day, $start->daysInMonth);
            }
        }

        $savedAt = now()->toDateTimeString();
        $this->store()->forever(self::MONTH_PREFIX . $month, ['saved_at' => $savedAt, 'days' => $days]);

        // Índice de meses sincronizados, para listarlos sin abrir cada archivo
        $this->store()->forever(self::MONTHS_KEY, [$month => [
            'saved_at' => $savedAt,
            'total' => array_sum(array_map(fn ($movements) => array_sum(array_column($movements, 2)), $days)),
        ]] + $this->months());

        return $days;
    }

    /**
     * Vuelve a consultar en Siigo los días que ya pasaron del mes en curso (que se guardan sueltos) y los reemplaza.
     *
     * @param callable|null $progress fn (int $day, int $days): void
     * @return array<string,array> movimientos por fecha
     */
    public function refreshDays(string $month, ?callable $progress = null): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);

        if (!$start->isSameMonth(now())) {
            throw new \InvalidArgumentException("El mes {$month} no es el mes en curso.");
        }

        $days = [];

        for ($day = 1; $day <= now()->day; $day++) {
            $date = $start->copy()->day($day)->toDateString();
            $startedAt = now()->toDateTimeString();
            $days[$date] = $this->storeDay($date, $this->fetchDay($date), $startedAt)['movements'];

            if ($progress) {
                $progress($day, now()->day);
            }
        }

        return $days;
    }

    /** Ventas por bodega y día del mes guardado: [bodega => [Y-m-d => valor]]. */
    public function monthTotals(string $month): array
    {
        $totals = [];
        $moved = config('siigo.sales_compliance.moved_warehouses');

        foreach ($this->month($month) as $date => $movements) {
            foreach ($movements as [, $warehouse, $amount]) {
                $warehouse = $moved[$warehouse] ?? $warehouse;
                $totals[$warehouse][$date] = ($totals[$warehouse][$date] ?? 0) + $amount;
            }
        }

        return $totals;
    }

    /** Movimientos ya guardados de un día suelto, sin consultar Siigo (null si no está guardado). */
    public function storedDay(string $date): ?array
    {
        return $this->store()->get(self::DAY_PREFIX . $date)['movements'] ?? null;
    }

    /* ----------------------------------------------------------------- Un día (tablero) */

    /**
     * Movimientos de un día. Hoy se vuelve a consultar cada cinco minutos en punto, con una sola consulta a la vez
     * aunque haya muchas personas mirando; los días anteriores quedan guardados.
     *
     * @return array{updated_at:string,movements:array}
     */
    public function day(string $date): array
    {
        $month = substr($date, 0, 7);

        if ($this->hasMonth($month)) {
            return ['updated_at' => $this->monthSavedAt($month), 'movements' => $this->month($month)[$date] ?? []];
        }

        $key = self::DAY_PREFIX . $date;

        if ($fresh = $this->fresh($key, $date)) {
            return $fresh;
        }

        $lock = $this->store()->lock("{$key}:LOCK", 300);

        try {
            $lock->block(120);
        } catch (LockTimeoutException $e) {
            // Otra persona sigue consultando: se muestra lo último que haya
            return $this->store()->get($key) ?? throw $e;
        }

        try {
            if ($fresh = $this->fresh($key, $date)) {
                return $fresh;
            }

            $startedAt = now()->toDateTimeString();

            return $this->storeDay($date, $this->fetchDay($date), $startedAt);
        } finally {
            $lock->release();
        }
    }

    private function closedDay(string $date): ?array
    {
        $data = $this->store()->get(self::DAY_PREFIX . $date);

        return $data && $this->isClosed($date, $data) ? $data['movements'] : null;
    }

    /** Se consultó después de que terminó el día: ya no cambia. */
    private function isClosed(string $date, array $data): bool
    {
        return Carbon::parse($data['updated_at'])->gt(Carbon::parse($date)->endOfDay());
    }

    /** Las ventas de hoy se renuevan en minutos exactos del reloj (4:00, 4:05, 4:10…), sin importar cuándo se consultaron. */
    private function refreshSlot(): Carbon
    {
        return now()->floorMinutes(config('siigo.sales_compliance.refresh_minutes'));
    }

    /** Segundos que faltan para el siguiente minuto de actualización (uno de más, para no llegar antes de la hora). */
    public function secondsToRefresh(): int
    {
        return (int) ceil(now()->diffInSeconds($this->refreshSlot()->addMinutes(config('siigo.sales_compliance.refresh_minutes')), true)) + 1;
    }

    /** Lo guardado del día, si todavía sirve: un día cerrado siempre; el de hoy, hasta el siguiente minuto de actualización. */
    private function fresh(string $key, string $date): ?array
    {
        $data = $this->store()->get($key);

        if (!$data) {
            return null;
        }

        if ($this->isClosed($date, $data)) {
            return $data;
        }

        $updatedAt = Carbon::parse($data['updated_at']);

        // Hoy sin ventas: puede ser que Siigo todavía no las muestre; se revisa de nuevo cada minuto, no cada cinco
        if (!$data['movements'] && $updatedAt->lte(now()->subSeconds(self::EMPTY_RECHECK_SECONDS))) {
            return null;
        }

        return $updatedAt->gte($this->refreshSlot()) ? $data : null;
    }

    /* ----------------------------------------------------------------- Consulta a Siigo */

    private function fetchDay(string $date): array
    {
        $startedAt = now()->toDateTimeString();
        $token = $this->client->token();

        // Siigo no incluye la fecha final: se pide hasta el día siguiente
        $query = ['created_start' => $date, 'created_end' => Carbon::parse($date)->addDay()->toDateString()];
        $documents = [];

        foreach (['invoices' => false, 'credit_notes' => true] as $endpoint => $creditNote) {
            foreach ($this->client->paginate(config("siigo.endpoints.api.{$endpoint}"), $query, $token) as $document) {
                $documents[] = $this->summarize($document, $creditNote);
            }
        }

        $this->storeUnits($date, $documents, $startedAt);

        return $this->movements($documents, $date);
    }

    /* ----------------------------------------------------------------- Documentos que ya trajo otro proceso */

    /** Lo único que se guarda de una factura o nota crédito de Siigo (nada del cliente). */
    public function summarize(array $document, bool $creditNote): array
    {
        $created = (string) data_get($document, 'metadata.created');
        $products = collect($document['items'] ?? [])
            ->reject(fn ($item) => in_array($item['code'] ?? null, config('siigo.invoices.excluded_product_codes'), true));

        return [
            'date' => substr($created, 0, 10),
            'time' => substr($created, 11, 8),
            'annulled' => !empty($document['annulled']),
            'amount' => round(($creditNote ? -1 : 1) * (float) ($document['total'] ?? 0), 2),
            'invoices' => $creditNote ? 0 : 1,
            'cost_center' => (int) ($document['cost_center'] ?? 0),
            // Fecha que lleva el documento: puede ser otra que la de creación (facturas hechas antes con fecha de otro día)
            'document_date' => substr((string) ($document['date'] ?? ''), 0, 10),
            // Pares de la factura, sin bolsas ni otros códigos que no son producto
            'units' => $creditNote ? 0 : (int) round($products->sum(fn ($item) => (float) ($item['quantity'] ?? 0))),
            // Asesora que hizo la venta (usuario vendedor de Siigo): para el Top 10 de los cortes 360
            'seller' => (int) ($document['seller'] ?? 0),
            'score360' => $creditNote ? 0.0 : self::score360((int) round($products->sum(fn ($item) => (float) ($item['quantity'] ?? 0))), (float) $products->sum(fn ($item) => (float) ($item['total'] ?? 0))),
            'products' => $this->products($products, $creditNote),
            'warehouses' => collect($document['items'] ?? [])->pluck('warehouse.id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all(),
        ];
    }

    /**
     * Guarda las ventas de los días que otro proceso ya descargó completos (todas las tiendas, facturas y notas crédito).
     *
     * @param array<int,array> $documents documentos pasados por summarize()
     * @param string           $startedAt cuándo empezó la descarga: lo que se vendió después todavía no está
     */
    public function storeDays(string $from, string $to, array $documents, string $startedAt): void
    {
        $byDate = collect($documents)->groupBy('date');

        for ($day = Carbon::parse($from)->startOfDay(); $day->toDateString() <= min($to, now()->toDateString()); $day->addDay()) {
            $date = $day->toDateString();
            $saved = $this->store()->get(self::DAY_PREFIX . $date);

            // No se pisa una consulta más reciente del tablero ni un mes ya cerrado
            if ($this->hasMonth(substr($date, 0, 7)) || ($saved && $saved['updated_at'] >= $startedAt)) {
                continue;
            }

            $dayDocuments = ($byDate[$date] ?? collect())->all();
            $this->storeUnits($date, $dayDocuments, $startedAt);
            $this->storeDay($date, $this->movements($dayDocuments, $date), $startedAt);
        }
    }

    /* ----------------------------------------------------------------- Unidades vendidas (tablero de ventas contra inventario) */

    /**
     * Unidades vendidas en un día, menos las devueltas, por bodega y producto (código|tipo|talla). Se guardan aparte y con
     * la misma consulta que trae las ventas: no cuestan otra consulta a Siigo ni cambian los movimientos.
     *
     * @return array{updated_at:string,units:array<int,array<string,int>>}|null
     */
    public function storedUnits(string $date): ?array
    {
        return $this->store()->get(self::UNITS_PREFIX . $date);
    }

    /** @param array<int,array> $documents documentos pasados por summarize() */
    public function storeUnits(string $date, array $documents, string $startedAt): array
    {
        $units = [];

        foreach ($documents as $document) {
            if ($document['date'] !== $date || $document['annulled']) {
                continue;
            }

            foreach ($document['products'] as [$warehouse, $product, $quantity]) {
                $units[$warehouse][$product] = ($units[$warehouse][$product] ?? 0) + $quantity;
            }
        }

        $data = ['updated_at' => $startedAt, 'units' => $units];

        // Un mes viejo que se sincroniza no necesita guardarlas: el tablero solo mira las últimas semanas
        if ($date >= now()->subDays(self::DAY_TTL_DAYS)->toDateString()) {
            $this->store()->put(self::UNITS_PREFIX . $date, $data, now()->addDays(self::DAY_TTL_DAYS));
        }

        return $data;
    }

    /**
     * Tipo y talla según la descripción de Siigo (REFERENCIA-COLOR-PROVEEDOR-TIPO-TALLA).
     * Null si no las trae: bolsas, muestras y productos inactivos.
     *
     * @return array{0:string,1:string}|null
     */
    public static function categoryAndSize(string $description): ?array
    {
        $parts = array_map(fn ($part) => mb_strtoupper(trim($part)), preg_split('/[-*]/', $description));
        $count = count($parts);

        return $count >= 4 && $parts[$count - 2] !== '' && $parts[$count - 1] !== '' ? [$parts[$count - 2], $parts[$count - 1]] : null;
    }

    /** Producto como se guarda en las unidades: código|tipo|talla. Null si la descripción no trae tipo y talla. */
    public static function productKey(string $code, string $description): ?string
    {
        $type = self::categoryAndSize($description);

        return $type ? mb_strtoupper(trim($code)) . '|' . implode('|', $type) : null;
    }

    /** @return array<int,array{0:int,1:string,2:int}> [bodega, producto, unidades (negativas si es devolución)] */
    private function products(iterable $items, bool $creditNote): array
    {
        $products = [];

        foreach ($items as $item) {
            $product = self::productKey((string) ($item['code'] ?? ''), (string) ($item['description'] ?? ''));
            $warehouse = (int) data_get($item, 'warehouse.id');

            if ($product && $warehouse) {
                $products[] = [$warehouse, $product, ($creditNote ? -1 : 1) * (int) round((float) ($item['quantity'] ?? 0))];
            }
        }

        return $products;
    }

    private function storeDay(string $date, array $movements, string $startedAt): array
    {
        $data = ['updated_at' => $startedAt, 'movements' => $movements];
        $this->store()->put(self::DAY_PREFIX . $date, $data, now()->addDays(self::DAY_TTL_DAYS));

        return $data;
    }

    private function movements(array $documents, string $date): array
    {
        $documents = array_filter($documents, fn ($document) => $document['date'] === $date && !$document['annulled']);
        $stores = $this->storesByCostCenter($documents);

        return collect($documents)
            ->map(fn ($document) => [
                $document['time'],
                // Con productos de varias bodegas (ej. una devolución de un par de otra tienda), cuenta para la tienda que hizo el documento
                count($document['warehouses']) === 1 ? $document['warehouses'][0] : ($stores[$document['cost_center']] ?? $document['warehouses'][0] ?? 0),
                $document['amount'],
                $document['invoices'],
                $document['cost_center'] ?? 0,
                !empty($document['document_date']) && $document['document_date'] !== $date ? $document['document_date'] : null,
                $document['units'] ?? 0,
                $document['score360'] ?? 0.0,
                $document['seller'] ?? 0,
            ])
            ->sortBy(0)
            ->values()
            ->all();
    }

    /**
     * Valor 360 de una factura, la misma regla del reporte de facturación 360 (InvoiceSiigoExport): desde 3 pares y
     * $200.000 (sin bolsas); cada 3 pares y cada $200.000 más sube un nivel, hasta 6, y vale el promedio de los dos niveles.
     */
    public static function score360(int $units, float $total): float
    {
        $byUnits = $units <= 2 ? 0 : min(6, intdiv($units - 3, 3) + 1);
        $byValue = $total < 200000 ? 0 : min(6, intdiv((int) $total, 200000));

        return $byUnits && $byValue ? ($byUnits + $byValue) / 2 : 0.0;
    }

    /** Bodega con la que más factura cada centro de costo en el día. */
    private function storesByCostCenter(array $documents): array
    {
        return collect($documents)
            ->filter(fn ($document) => $document['cost_center'] && count($document['warehouses']) === 1)
            ->groupBy('cost_center')
            ->map(fn ($group) => $group->countBy(fn ($document) => $document['warehouses'][0])->sortDesc()->keys()->first())
            ->all();
    }

    private function store(): Repository
    {
        return Cache::store(config('siigo.sales_compliance.sales_store'));
    }
}
