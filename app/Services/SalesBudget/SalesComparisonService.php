<?php

namespace App\Services\SalesBudget;

use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;

/**
 * Comparativo de ventas por tienda: un mes hasta un día de corte, frente al mismo mes del año anterior y, si se pide,
 * frente a otro mes (por defecto el anterior), los dos hasta el mismo día. Si el corte es hoy, los meses comparados
 * se cuentan también hasta la misma hora, para que la comparación sea pareja.
 */
class SalesComparisonService
{
    /** Días que la caché guarda sueltos los días de un mes no sincronizado (igual que SiigoSalesCacheService). */
    private const LOOSE_DAYS = 60;

    /** @var array<string,array> meses ya leídos en esta consulta */
    private array $months = [];

    public function __construct(private SiigoSalesCacheService $sales, private SiigoSalesWarehousesService $warehouses)
    {
    }

    /**
     * @param string      $month mes que se mira (AAAA-MM)
     * @param string|null $base  mes con el que se compara, además del año anterior (null = solo año anterior)
     * @param string|null $cut   día de corte dentro del mes (null = hoy si es el mes en curso, si no el último día)
     */
    public function compare(string $month, ?string $base, ?string $cut = null): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $today = now()->startOfDay();
        $cutDate = $cut ? Carbon::parse($cut) : ($start->isSameMonth($today) ? $today->copy() : $start->copy()->endOfMonth()->startOfDay());
        $cutDay = $cutDate->day;
        $isToday = $cutDate->isSameDay($today);

        $current = $this->period($month, $cutDay, null);
        // Si el corte es hoy, lo de hoy va hasta la hora de la consulta y los otros meses se cortan a esa misma hora
        $clock = $isToday ? $current['clock'] : null;
        $lastYear = $this->period($start->copy()->subYearNoOverflow()->format('Y-m'), $cutDay, $clock);
        $previous = $base ? $this->period($base, $cutDay, $clock) : null;

        $all = $this->warehouses->all();
        $order = array_flip(config('siigo.sales_compliance.store_order'));
        $rows = [];

        foreach ($all as $id => $name) {
            $rows[] = ['id' => $id, 'name' => $name] + $this->compareValues(
                $current['stores'][$id] ?? ['sales' => 0, 'invoices' => 0],
                $previous ? ($previous['available'] ? $previous['stores'][$id] ?? ['sales' => 0, 'invoices' => 0] : null) : null,
                $lastYear['available'] ? $lastYear['stores'][$id] ?? ['sales' => 0, 'invoices' => 0] : null
            );
        }

        usort($rows, fn ($a, $b) => [$order[$a['id']] ?? PHP_INT_MAX, $a['name']] <=> [$order[$b['id']] ?? PHP_INT_MAX, $b['name']]);

        $sum = fn (?array $period) => $period && $period['available']
            ? ['sales' => array_sum(array_column(array_intersect_key($period['stores'], $all), 'sales')), 'invoices' => array_sum(array_column(array_intersect_key($period['stores'], $all), 'invoices'))]
            : null;

        return [
            'month' => $month,
            'cut' => $cutDate->toDateString(),
            'cut_day' => $cutDay,
            'is_today' => $isToday,
            'clock' => $clock ? substr($clock, 0, 5) : null,
            'updated_at' => $current['updated_at'],
            'periods' => [
                'current' => $this->describe($current),
                'previous' => $previous ? $this->describe($previous) : null,
                'last_year' => $this->describe($lastYear),
            ],
            'stores' => $rows,
            'total' => $this->compareValues($sum($current), $previous ? $sum($previous) : null, $sum($lastYear)),
        ];
    }

    /**
     * Venta de un mes del día 1 al día de corte (o el último día del mes, si tiene menos días), por tienda y por día.
     * Como el reporte de Siigo, cada documento cuenta en su fecha (no en el día en que se creó): se leen también el mes
     * anterior y el siguiente, porque hay facturas hechas antes con fecha de otro mes (Black Friday) y notas crédito tardías.
     */
    private function period(string $month, int $cutDay, ?string $clock): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $lastDay = min($cutDay, $start->daysInMonth);
        $synced = $this->sales->hasMonth($month);
        $period = ['month' => $month, 'last_day' => $lastDay, 'available' => true, 'synced' => $synced, 'stores' => [], 'daily' => [], 'clock' => null, 'updated_at' => null];

        if ($start->isFuture()) {
            return ['available' => false, 'reason' => 'future'] + $period;
        }

        // Un mes viejo que no se sincronizó tendría que consultarse día por día en Siigo: no se hace desde aquí
        if (!$synced && $start->lt(now()->subDays(self::LOOSE_DAYS)->startOfMonth())) {
            return ['available' => false, 'reason' => 'not_synced'] + $period;
        }

        $from = $start->toDateString();
        $to = $start->copy()->day($lastDay)->toDateString();
        $byDay = [];

        foreach ($this->createdDays($month, $period) as $created => $movements) {
            foreach ($movements as $movement) {
                $date = $movement[5] ?? $created;

                if ($date < $from || $date > $to) {
                    continue;
                }

                // El día de corte de un mes comparado, solo lo creado hasta la misma hora de hoy
                if ($clock && $created === $to && strcmp($movement[0], $clock) > 0) {
                    continue;
                }

                $byDay[(int) substr($date, 8, 2)][] = $movement;
            }
        }

        foreach ([$start->copy()->subMonthNoOverflow(), $start->copy()->addMonthNoOverflow()] as $neighbor) {
            foreach ($this->storedDays($neighbor->format('Y-m')) as $created => $movements) {
                foreach ($movements as $movement) {
                    $date = $movement[5] ?? null;

                    if ($date !== null && $date >= $from && $date <= $to) {
                        $byDay[(int) substr($date, 8, 2)][] = $movement;
                    }
                }
            }
        }

        ksort($byDay);
        $excluded = array_flip(config('siigo.sales_compliance.excluded_cost_centers', []));
        $storeOf = $this->costCenterStores($byDay, $excluded);
        $moved = config('siigo.sales_compliance.moved_warehouses');
        $stores = $this->warehouses->all();

        for ($day = 1; $day <= $lastDay; $day++) {
            $daily = 0;

            foreach ($byDay[$day] ?? [] as $movement) {
                [, $warehouse, $amount, $invoices] = $movement;
                $costCenter = (int) ($movement[4] ?? 0);

                // Como el reporte de Siigo por centro de costo: Administración no es una tienda y un documento sin centro
                // de costo no aparece (los guardados antes de que se guardara el centro de costo sí cuentan)
                if (isset($excluded[$costCenter]) || (array_key_exists(4, $movement) && $costCenter === 0)) {
                    continue;
                }

                // Cada documento cuenta para la tienda de su centro de costo (una devolución, para la que la recibió)
                $warehouse = $storeOf[$costCenter] ?? $warehouse;
                $warehouse = $moved[$warehouse] ?? $warehouse;
                $period['stores'][$warehouse]['sales'] = ($period['stores'][$warehouse]['sales'] ?? 0) + $amount;
                $period['stores'][$warehouse]['invoices'] = ($period['stores'][$warehouse]['invoices'] ?? 0) + $invoices;
                // La gráfica suma solo las tiendas (no la bodega WEB ni las internas), igual que el total de la tabla
                $daily += isset($stores[$warehouse]) ? $amount : 0;
            }

            // Los días que todavía no llegan no van en la gráfica
            if ($start->copy()->day($day)->isFuture()) {
                break;
            }

            $period['daily'][$day] = $daily;
        }

        return $period;
    }

    /**
     * Movimientos del mes por día de creación: todo el mes, porque algo creado después del corte puede tener fecha anterior.
     * Un mes sin sincronizar se pide día por día hasta hoy; hoy también trae la hora de los datos.
     */
    private function createdDays(string $month, array &$period): array
    {
        if ($period['synced']) {
            $period['updated_at'] = $this->sales->monthSavedAt($month);

            return $this->monthCached($month);
        }

        $start = Carbon::createFromFormat('!Y-m', $month);
        $days = [];

        for ($date = $start->copy(); $date->isSameMonth($start) && !$date->isFuture(); $date->addDay()) {
            $data = $this->sales->day($date->toDateString());
            $days[$date->toDateString()] = $data['movements'];
            $period['updated_at'] = $data['updated_at'];

            if ($date->isToday()) {
                $period['clock'] = Carbon::parse($data['updated_at'])->format('H:i:s');
            }
        }

        return $days;
    }

    /** Lo ya guardado de un mes vecino (sincronizado o días sueltos), sin consultar Siigo. */
    private function storedDays(string $month): array
    {
        if ($this->sales->hasMonth($month)) {
            return $this->monthCached($month);
        }

        $start = Carbon::createFromFormat('!Y-m', $month);
        $days = [];

        for ($date = $start->copy(); $date->isSameMonth($start) && !$date->isFuture(); $date->addDay()) {
            if (($movements = $this->sales->storedDay($date->toDateString())) !== null) {
                $days[$date->toDateString()] = $movements;
            }
        }

        return $days;
    }

    /** Un mismo mes se lee una sola vez por consulta (el comparativo puede pedirlo hasta tres veces). */
    private function monthCached(string $month): array
    {
        return $this->months[$month] ??= $this->sales->month($month);
    }

    /**
     * Tienda de cada centro de costo: la bodega desde la que más facturas hizo en el periodo.
     * Así una tienda nueva queda sola, sin tener que escribir su centro de costo en ningún lado.
     *
     * @return array<int,int> [centro de costo => bodega]
     */
    private function costCenterStores(array $byDay, array $excluded): array
    {
        $count = [];

        foreach ($byDay as $movements) {
            foreach ($movements as $movement) {
                $costCenter = (int) ($movement[4] ?? 0);

                if ($costCenter && $movement[3] > 0 && !isset($excluded[$costCenter])) {
                    $count[$costCenter][$movement[1]] = ($count[$costCenter][$movement[1]] ?? 0) + 1;
                }
            }
        }

        return array_map(function ($warehouses) {
            arsort($warehouses);

            return array_key_first($warehouses);
        }, $count);
    }

    /** Lo que se muestra de cada periodo: mes, hasta qué día y la venta de las tiendas por día (para la gráfica). */
    private function describe(array $period): array
    {
        $stores = $this->warehouses->all();

        return [
            'month' => $period['month'],
            'last_day' => $period['last_day'],
            'available' => $period['available'],
            'reason' => $period['reason'] ?? null,
            'synced' => $period['synced'],
            'daily' => $period['available'] ? array_map(fn ($amount) => round($amount), $period['daily']) : [],
            'stores_with_sales' => count(array_filter(array_intersect_key($period['stores'], $stores), fn ($store) => $store['sales'] > 0)),
        ];
    }

    /** Venta de cada periodo y cuánto cambió frente al mes comparado y frente al año anterior. */
    private function compareValues(?array $current, ?array $previous, ?array $lastYear): array
    {
        $sales = round($current['sales'] ?? 0);

        return [
            'sales' => $sales,
            'invoices' => (int) ($current['invoices'] ?? 0),
            'previous' => $previous === null ? null : round($previous['sales']),
            'last_year' => $lastYear === null ? null : round($lastYear['sales']),
        ] + $this->change('month', $sales, $previous === null ? null : round($previous['sales']))
          + $this->change('year', $sales, $lastYear === null ? null : round($lastYear['sales']));
    }

    /** Diferencia en pesos, crecimiento en porcentaje y cuántas veces es la venta. Sin venta para comparar, no hay porcentaje. */
    private function change(string $key, float $sales, ?float $base): array
    {
        return [
            "difference_{$key}" => $base === null ? null : $sales - $base,
            "growth_{$key}" => $base > 0 ? round(($sales / $base - 1) * 100, 1) : null,
            "times_{$key}" => $base > 0 ? round($sales / $base, 2) : null,
        ];
    }
}
