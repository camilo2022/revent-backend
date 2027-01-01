<?php

namespace App\Services;

use App\Services\AlterVision\AlterVisionClient;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Conversión por hora y tienda: facturas de venta de Siigo ÷ grupos que entraron según AlterVision.
 * Las facturas son las mismas del tablero de cumplimiento, por la hora en que se hicieron.
 */
class ConversionService
{
    private const VISITORS_PREFIX = 'ALTERVISION:GROUPS-HOUR:';
    private const ENTRIES_PREFIX = 'ALTERVISION:ENTRIES:';
    private const STORES_KEY = 'ALTERVISION:STORES';

    public function __construct(
        private AlterVisionClient $alterVision,
        private SiigoSalesCacheService $sales,
        private SiigoSalesWarehousesService $warehouses
    ) {
    }

    public function board(string $date): array
    {
        $names = $this->warehouses->all();
        [$visitors, $unmatched] = $this->visitors($date, $names);
        $invoices = array_intersect_key($this->invoices($date), $names);
        $hours = [];
        $stores = [];

        foreach ($names as $id => $name) {
            // Una tienda sin contador no tiene conversión: no se mezcla con las que sí lo tienen
            if (!isset($visitors[$id])) {
                continue;
            }

            $row = ['id' => $id, 'name' => $name, 'hours' => []];

            foreach (array_unique([...array_keys($visitors[$id]), ...array_keys($invoices[$id] ?? [])]) as $hour) {
                $row['hours'][$hour] = $this->rate($visitors[$id][$hour] ?? 0, $invoices[$id][$hour] ?? 0);
                $hours[$hour] = $hour;
            }

            $stores[] = $row + $this->rate(array_sum($visitors[$id]), array_sum($invoices[$id] ?? []));
        }

        sort($hours);

        return [
            'date' => $date,
            'hours' => $hours,
            'stores' => $stores,
            'total' => $this->rate(array_sum(array_column($stores, 'visitors')), array_sum(array_column($stores, 'invoices'))),
            // Para que nada se quede por fuera sin que se note
            'without_counter' => array_values(array_diff_key($names, $visitors)),
            'unmatched' => $unmatched,
        ];
    }

    /** @return array<int,array{people:int,groups:int}> bodega => entradas del día (solo las tiendas con contador) */
    public function entriesByStore(string $date): array
    {
        $entries = $this->remember(self::ENTRIES_PREFIX . $date, $date, fn () => $this->alterVision->entriesOfDay($date));
        $stores = [];

        foreach ($this->stores($this->warehouses->all())[0] as $alias => $id) {
            // Sin entradas en todo el día es que la cámara no estaba contando
            if (($entries['people'][$alias] ?? 0) > 0) {
                $stores[$id] = ['people' => (int) $entries['people'][$alias], 'groups' => (int) ($entries['groups'][$alias] ?? 0)];
            }
        }

        return $stores;
    }

    /** Sin usuario de AlterVision los tableros no muestran visitas. */
    public static function isConfigured(): bool
    {
        return (string) config('services.altervision.username') !== '';
    }

    /** @return array{visitors:int,invoices:int,conversion:?float} */
    private function rate(int $visitors, int $invoices): array
    {
        return ['visitors' => $visitors, 'invoices' => $invoices, 'conversion' => $visitors > 0 ? round($invoices / $visitors * 100, 1) : null];
    }

    /** @return array<int,array<int,int>> [bodega => [hora => facturas]], sin contar las notas crédito */
    private function invoices(string $date): array
    {
        $moved = config('siigo.sales_compliance.moved_warehouses');
        $invoices = [];

        foreach ($this->sales->day($date)['movements'] as [$time, $warehouse, , $count]) {
            if ($count > 0) {
                $warehouse = $moved[$warehouse] ?? $warehouse;
                $hour = (int) substr($time, 0, 2);
                $invoices[$warehouse][$hour] = ($invoices[$warehouse][$hour] ?? 0) + $count;
            }
        }

        return $invoices;
    }

    /** @return array{0:array<int,array<int,int>>,1:array<int,string>} [[bodega => [hora => grupos]], tiendas de AlterVision sin bodega] */
    private function visitors(string $date, array $names): array
    {
        [$warehouses, $unmatched] = $this->stores($names);
        $visitors = [];

        foreach ($this->remember(self::VISITORS_PREFIX . $date, $date, fn () => $this->alterVision->groupsPerHour($date)) as $hour => $groups) {
            foreach ($groups as $alias => $count) {
                if ($id = $warehouses[$alias] ?? null) {
                    $visitors[$id][$hour] = ($visitors[$id][$hour] ?? 0) + (int) $count;
                }
            }
        }

        return [$visitors, $unmatched];
    }

    /** @return array{0:array<int|string,int>,1:array<int,string>} [[alias => bodega], tiendas de AlterVision sin bodega] */
    private function stores(array $names): array
    {
        $warehouses = [];
        $unmatched = [];

        foreach ($this->store()->remember(self::STORES_KEY, now()->addHours(12), fn () => $this->alterVision->stores()) as $store) {
            $id = config('services.altervision.stores')[$store['alias_id']] ?? $this->match((string) $store['name'], $names);

            if ($id === null) {
                $unmatched[] = $store['name'];
            } else {
                $warehouses[(string) $store['alias_id']] = $id;
            }
        }

        return [$warehouses, $unmatched];
    }

    /** Un día terminado ya casi no cambia; hoy se consulta de nuevo cada 5 minutos. */
    private function remember(string $key, string $date, callable $fetch): array
    {
        return $this->store()->remember($key, $date === now()->toDateString() ? now()->addMinutes(5) : now()->addDay(), $fetch);
    }

    /** Bodega de Siigo cuyo nombre está dentro del de AlterVision ("Revent Único Cali" => UNICO CALI); la de nombre más largo. */
    private function match(string $name, array $names): ?int
    {
        $plain = fn (string $text) => ' ' . Str::squish(preg_replace('/[^A-Z0-9]+/', ' ', Str::upper(Str::ascii($text)))) . ' ';

        return collect($names)
            ->filter(fn ($warehouse) => str_contains($plain($name), $plain($warehouse)))
            ->sortByDesc(fn ($warehouse) => strlen($warehouse))
            ->keys()
            ->first();
    }

    private function store(): Repository
    {
        return Cache::store(config('siigo.sales_compliance.sales_store'));
    }
}
