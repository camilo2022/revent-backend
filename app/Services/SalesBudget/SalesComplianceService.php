<?php

namespace App\Services\SalesBudget;

use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;

/**
 * Cumplimiento del presupuesto de un día por tienda, con los cortes de config('siigo.sales_compliance.schedule').
 *
 * El porcentaje de cada corte es acumulado, por eso siempre sube. Si la tienda mejoró o aflojó lo dice el ritmo: lo que vendió
 * en ese tramo frente a lo que le tocaba en ese tramo (de 12 a 2 le tocan 15 puntos; si hizo 7,5 el ritmo fue 50%).
 * La flecha compara el ritmo del tramo con el del tramo anterior; el primero se compara con la meta (100%).
 */
class SalesComplianceService
{
    /** Parte del tramo en curso que debe haber pasado para medir su ritmo: recién empezado, una sola venta lo dispara. */
    private const MIN_SEGMENT = 0.2;

    public function __construct(
        private SiigoSalesCacheService $sales,
        private SiigoSalesWarehousesService $warehouses,
        private SalesBudgetStore $budgets
    ) {
    }

    /**
     * @param int[] $only tiendas a mostrar (vacío = todas); los totales y la comparación son solo de ellas
     * @param string|null $compareDate día contra el que se compara; sin él, el mismo día de la semana pasada
     */
    public function day(string $date, array $only = [], ?string $compareDate = null): array
    {
        $isToday = $date === now()->toDateString();
        $all = $this->warehouses->all();
        $warehouses = array_intersect_key($all, array_flip($only)) ?: $all;
        $budget = $this->budgets->get(substr($date, 0, 7));
        $day = $this->sales->day($date);
        // Hora hasta la que se mira: hoy, la de los datos (un corte se cierra cuando ya se consultó después de su hora); un día pasado, completo
        $clock = $isToday ? Carbon::parse($day['updated_at'])->format('H:i:s') : '24:00:00';
        $weekAgoDate = Carbon::parse($date)->subWeek()->toDateString();
        $lastWeekDate = $compareDate ?: $weekAgoDate;
        $lastWeek = $this->sales->day($lastWeekDate);

        $byWarehouse = [];

        foreach ($this->movements($day) as $movement) {
            $byWarehouse[$movement[1]][] = $movement;
        }

        $cuts = $this->cuts($clock);
        $stores = [];

        foreach ($warehouses as $id => $name) {
            $stores[] = $this->row(SiigoSalesWarehousesService::label($id, $name), $byWarehouse[$id] ?? [], $budget['stores'][$id]['days'][$date]['amount'] ?? null, $cuts, $clock) + ['id' => $id, 'store' => $name];
        }

        $order = array_flip(config('siigo.sales_compliance.store_order'));
        usort($stores, fn ($a, $b) => [$order[$a['id']] ?? PHP_INT_MAX, $a['store']] <=> [$order[$b['id']] ?? PHP_INT_MAX, $b['store']]);

        $movements = array_merge([], ...array_values(array_intersect_key($byWarehouse, $warehouses)));
        $withBudget = array_filter($stores, fn ($store) => $store['budget'] !== null);
        $budgeted = array_merge([], ...array_map(fn ($store) => $byWarehouse[$store['id']] ?? [], array_values($withBudget)));
        $totalBudget = array_sum(array_column($withBudget, 'budget')) ?: null;

        // La venta total es de todas las tiendas; el cumplimiento, solo de las que tienen presupuesto ese día
        $total = $this->row('Total general', $budgeted, $totalBudget, $cuts, $clock);
        $total['total'] = $this->until($movements, $clock);
        $total['invoices'] = array_sum(array_column($movements, 3));
        $total['ticket'] = $total['invoices'] > 0 ? round($total['total'] / $total['invoices']) : null;
        $total['units_per_ticket'] = $this->unitsPerTicket($movements);

        $lastWeekSales = $this->until(
            array_filter($this->movements($lastWeek), fn ($movement) => isset($warehouses[$movement[1]])),
            $clock
        );

        return [
            'date' => $date,
            'is_today' => $isToday,
            'clock' => $isToday ? substr($clock, 0, 5) : null,
            // Hora de apertura, solo si hoy todavía no han abierto
            'opens_at' => strcmp($clock, $this->opening() . ':00') < 0 ? Carbon::createFromFormat('H:i', $this->opening())->format('g A') : null,
            'updated_at' => $day['updated_at'],
            'next_in' => $isToday ? $this->sales->secondsToRefresh() : null,
            'has_budget' => $totalBudget !== null,
            'cuts' => array_map(fn ($cut) => ['key' => $cut['key'], 'label' => $cut['label'], 'state' => $cut['state'], 'expected' => $cut['expected']], $cuts),
            'options' => collect($all)->map(fn ($name, $id) => ['id' => $id, 'label' => SiigoSalesWarehousesService::label($id, $name)])->values()->all(),
            'color_ranges' => $this->colorRanges($cuts),
            'stores' => $stores,
            'total' => $total,
            'last_week' => [
                'date' => $lastWeekDate,
                'is_week_ago' => $lastWeekDate === $weekAgoDate,
                'total' => round($lastWeekSales),
                'difference' => round($total['total'] - $lastWeekSales),
            ],
        ];
    }

    /** Movimientos del día; lo de una bodega que cambió de número cuenta para la nueva. */
    private function movements(array $day): array
    {
        $moved = config('siigo.sales_compliance.moved_warehouses');

        return array_map(fn ($movement) => array_replace($movement, [1 => $moved[$movement[1]] ?? $movement[1]]), $day['movements']);
    }

    /** Porcentaje del presupuesto que se debería llevar a una hora: línea recta entre un corte y el siguiente. */
    public function expectedAt(string $time): float
    {
        $seconds = $this->seconds($time);
        $previous = null;

        foreach (config('siigo.sales_compliance.schedule') as $hour => $percent) {
            $at = $this->seconds($hour);

            if ($seconds <= $at) {
                if ($previous === null) {
                    return (float) $percent;
                }

                return $previous[1] + ($percent - $previous[1]) * ($seconds - $previous[0]) / ($at - $previous[0]);
            }

            $previous = [$at, $percent];
        }

        return 100.0;
    }

    /** Cortes del día: los que ya pasaron, el que está en curso (con lo esperado a esta hora) y los que faltan. */
    private function cuts(string $clock): array
    {
        $cuts = [];
        // Antes de abrir no hay ningún corte corriendo
        $running = strcmp($clock, $this->opening() . ':00') < 0;
        $before = 0.0;
        $closing = array_key_last(config('siigo.sales_compliance.schedule'));

        foreach (array_slice(config('siigo.sales_compliance.schedule'), 1, null, true) as $hour => $percent) {
            // El cierre sigue en curso después de su hora: la meta ya es el 100%, pero las ventas suman hasta la medianoche
            $until = $hour === $closing ? '24:00:00' : "{$hour}:00";
            $done = strcmp($until, $clock) <= 0;
            $state = $done ? 'cerrado' : ($running ? 'pendiente' : 'en curso');
            $running = $running || !$done;

            $expected = $done || $state === 'pendiente' ? (float) $percent : $this->expectedAt($clock);

            $cuts[] = [
                'key' => $hour,
                'label' => $hour === $closing ? 'Cierre' : Carbon::createFromFormat('H:i', $hour)->format('g A'),
                'state' => $state,
                'until' => $done ? $until : $clock,
                'expected' => round($expected, 2),
                // Puntos que tocaban en este tramo (null si apenas empieza)
                'segment' => $expected - $before >= ($percent - $before) * self::MIN_SEGMENT ? $expected - $before : null,
            ];

            $before = (float) $percent;
        }

        return $cuts;
    }

    /** Desde qué porcentaje del presupuesto empieza cada color en cada corte (azul, verde, naranja, amarillo). */
    private function colorRanges(array $cuts): array
    {
        $ranges = [];

        foreach ($cuts as $cut) {
            // El corte en curso se muestra con la meta de esta hora y también con la del corte completo
            // (pasada la hora del cierre son la misma)
            if ($cut['state'] === 'en curso' && $cut['segment'] && $cut['expected'] < config('siigo.sales_compliance.schedule')[$cut['key']]) {
                $ranges[] = ['label' => 'Ahora (' . substr($cut['until'], 0, 5) . ')', 'now' => true] + $this->minimums($cut['expected']);
            }

            $ranges[] = ['label' => $cut['label'], 'now' => false] + $this->minimums((float) config('siigo.sales_compliance.schedule')[$cut['key']]);
        }

        return $ranges;
    }

    private function minimums(float $goal): array
    {
        return ['goal' => round($goal, 2), 'minimums' => array_map(fn ($level) => round($goal * $level / 100, 2), $this->levels($goal))];
    }

    private function levels(float $expected): array
    {
        return config('siigo.sales_compliance.' . ($expected >= 100 ? 'levels_day' : 'levels'));
    }

    private function row(string $name, array $movements, ?int $budget, array $cuts, string $clock): array
    {
        $total = $this->until($movements, $clock);
        $invoices = array_sum(array_column($movements, 3));
        $cells = [];
        $before = 0.0;
        $lastRhythm = 100;

        foreach ($cuts as $cut) {
            if ($cut['state'] === 'pendiente') {
                $cells[] = null;
                continue;
            }

            $amount = $this->until($movements, $cut['until']);
            $percent = $budget ? round($amount * 100 / $budget, 1) : null;
            $rhythm = $budget && $cut['segment'] ? round(($amount - $before) * 10000 / $budget / $cut['segment']) : null;

            $cells[] = [
                'amount' => round($amount),
                'percent' => $percent,
                // Lo vendido en el tramo frente a lo que tocaba, y cuántos puntos cambió frente al tramo anterior
                'rhythm' => $rhythm,
                'trend' => $rhythm !== null ? $rhythm - $lastRhythm : null,
                'level' => $this->level($percent, $cut['expected']),
            ];

            $before = $amount;
            $lastRhythm = $rhythm ?? $lastRhythm;
        }

        $percent = $budget ? round($total * 100 / $budget, 1) : null;
        $budgetNow = $budget ? round($budget * $this->expectedAt($clock) / 100) : null;

        return [
            'name' => $name,
            'budget' => $budget,
            'total' => round($total),
            'percent' => $percent,
            'level' => $this->level($percent, $this->expectedAt($clock)),
            // Lo que debería llevar a esta hora (un día cerrado, todo el presupuesto)
            'budget_now' => $budgetNow,
            // Contra lo anterior: positivo si va por encima, negativo si va por debajo; null si todavía no le toca vender
            'difference' => $budgetNow ? round($total - $budgetNow) : null,
            'invoices' => $invoices,
            'ticket' => $invoices > 0 ? round($total / $invoices) : null,
            'units_per_ticket' => $this->unitsPerTicket($movements),
            'cuts' => $cells,
        ];
    }

    /** Nivel del color: 1 azul (cumple la meta), 2 verde, 3 naranja, 4 amarillo y 5 rojo; null si todavía no se espera nada. */
    private function level(?float $percent, float $expected): ?int
    {
        if ($percent === null || $expected <= 0) {
            return null;
        }

        $reached = round($percent * 100 / $expected, 2);

        $levels = $this->levels($expected);

        foreach ($levels as $i => $minimum) {
            if ($reached >= $minimum) {
                return $i + 1;
            }
        }

        return count($levels) + 1;
    }

    /** Pares por factura; null si no hay facturas o los datos se guardaron antes de que se contaran los pares. */
    public static function unitsPerTicket(array $movements): ?float
    {
        $invoices = 0;
        $units = 0;

        foreach ($movements as $movement) {
            if ($movement[3] > 0) {
                if (!array_key_exists(6, $movement)) {
                    return null;
                }

                $invoices += $movement[3];
                $units += $movement[6];
            }
        }

        return $invoices > 0 ? round($units / $invoices, 1) : null;
    }

    /** Venta acumulada hasta una hora, incluida (las 12:00:00 cuentan para el corte de las 12). */
    private function until(array $movements, string $time): float
    {
        return (float) array_sum(array_map(fn ($movement) => strcmp($movement[0], $time) <= 0 ? $movement[2] : 0, $movements));
    }

    private function opening(): string
    {
        return array_key_first(config('siigo.sales_compliance.schedule'));
    }

    private function seconds(string $time): int
    {
        [$hours, $minutes, $seconds] = array_pad(array_map('intval', explode(':', $time)), 3, 0);

        return $hours * 3600 + $minutes * 60 + $seconds;
    }
}
