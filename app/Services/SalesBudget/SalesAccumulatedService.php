<?php

namespace App\Services\SalesBudget;

use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;

/**
 * Cumplimiento acumulado del mes por tienda: lo vendido del día 1 al día elegido (hoy, hasta la hora de los datos) frente al
 * presupuesto de esos mismos días; el de hoy, solo la parte que le toca a esta hora según los cortes.
 *
 * La proyección del cierre no sale de promedios: el mes con que se compara (por defecto el mismo del año anterior) dice qué
 * parte de su venta del mes ya llevaba a la misma fecha y hora, y la venta de ahora se lleva al mes con esa misma proporción.
 * Las ventas cuentan por bodega, igual que el cumplimiento del día.
 */
class SalesAccumulatedService
{
    /** Días que la caché guarda sueltos los días de un mes no sincronizado (igual que SiigoSalesCacheService). */
    private const LOOSE_DAYS = 60;

    public function __construct(
        private SiigoSalesCacheService $sales,
        private SiigoSalesWarehousesService $warehouses,
        private SalesBudgetStore $budgets,
        private SalesComplianceService $compliance
    ) {
    }

    /**
     * @param int[]       $only tiendas a mostrar (vacío = todas); los totales son solo de ellas
     * @param string|null $base mes con el que se proyecta (AAAA-MM); sin él, el mismo mes del año anterior
     */
    public function month(string $date, array $only = [], ?string $base = null): array
    {
        $cut = Carbon::parse($date)->startOfDay();
        $month = $cut->format('Y-m');
        $isToday = $cut->isToday();
        $all = $this->warehouses->all();
        $warehouses = array_intersect_key($all, array_flip($only)) ?: $all;

        $today = $isToday ? $this->sales->day($cut->toDateString()) : null;
        // Hoy se mira hasta la hora de los datos; un día pasado, completo
        $clock = $today ? Carbon::parse($today['updated_at'])->format('H:i:s') : null;
        $current = $this->period($month, $cut->day, $clock, $today);

        if (!$current['available']) {
            throw new \DomainException('Ese mes no está sincronizado: no se puede sumar desde aquí. Elige un mes más reciente.');
        }

        $baseMonth = $base ?: $cut->copy()->subYearNoOverflow()->format('Y-m');
        $baseDays = Carbon::createFromFormat('!Y-m', $baseMonth)->daysInMonth;
        // El último día del mes se compara con el último del mes base; si el mes base no tiene ese día, se toma completo
        $baseCutDay = $cut->day === $cut->daysInMonth ? $baseDays : min($cut->day, $baseDays);
        $baseClock = $cut->day > $baseDays ? null : $clock;
        $compared = $this->period($baseMonth, $baseCutDay, $baseClock);
        $comparedMonth = $compared['available'] ? $this->period($baseMonth, 31, null) : $compared;

        $budget = $this->budgets->get($month);
        // A esta hora debería llevar esta parte del presupuesto de hoy
        $todayShare = $clock ? $this->compliance->expectedAt($clock) / 100 : 1.0;

        $rows = [];

        // Se arman todas las tiendas: la proporción combinada no puede depender del filtro
        foreach ($all as $id => $name) {
            $rows[] = $this->row(
                SiigoSalesWarehousesService::label($id, $name),
                $current['stores'][$id] ?? ['sales' => 0, 'invoices' => 0],
                $this->budgetUntil($budget['stores'][$id]['days'] ?? null, $cut, $todayShare),
                $this->budgetMonth($budget['stores'][$id]['days'] ?? null),
                $compared['available'] ? ($compared['stores'][$id]['sales'] ?? 0) : null,
                $comparedMonth['available'] ? ($comparedMonth['stores'][$id]['sales'] ?? 0) : null
            ) + ['id' => $id, 'store' => $name];
        }

        // Una tienda sin venta en el mes comparado (nueva) se proyecta con la proporción de todas las que sí tienen
        $withShare = array_filter($rows, fn ($row) => $row['share'] !== null);
        $lastYearMonths = array_sum(array_column($withShare, 'last_year_month'));
        $combinedShare = $lastYearMonths > 0 ? array_sum(array_column($withShare, 'last_year')) / $lastYearMonths : null;

        foreach ($rows as &$row) {
            $row['projection_basis'] = $row['projection'] !== null ? 'store' : null;

            // Una tienda que abrió durante el mes base llevaba muy poco a la fecha: su proporción dispararía la proyección
            if ($row['projection'] !== null && $combinedShare && $row['share'] < $combinedShare * 50) {
                $row['projection'] = null;
            }

            if ($row['projection'] === null && $combinedShare && $row['sales'] > 0) {
                $row['projection'] = round($row['sales'] / $combinedShare);
                $row['projection_percent'] = $row['budget_month'] ? round($row['projection'] * 100 / $row['budget_month'], 1) : null;
                $row['projection_basis'] = 'total';
            }
        }
        unset($row);

        $rows = array_values(array_filter($rows, fn ($row) => isset($warehouses[$row['id']])));

        $order = array_flip(config('siigo.sales_compliance.store_order'));
        usort($rows, fn ($a, $b) => [$order[$a['id']] ?? PHP_INT_MAX, $a['store']] <=> [$order[$b['id']] ?? PHP_INT_MAX, $b['store']]);

        // La venta total es de todas las tiendas; el cumplimiento, solo de las que tienen presupuesto
        $withBudget = array_filter($rows, fn ($row) => $row['budget'] !== null);
        $sum = fn (array $list, string $key) => array_sum(array_map(fn ($row) => $row[$key] ?? 0, $list));
        $totalBudget = $withBudget ? $sum($withBudget, 'budget') : null;
        $totalMonth = $withBudget ? $sum($withBudget, 'budget_month') : null;
        $budgetedSales = $sum($withBudget, 'sales');
        $projected = array_filter($rows, fn ($row) => $row['projection'] !== null);
        $projectedBudgeted = array_filter($withBudget, fn ($row) => $row['projection'] !== null);
        $lastYear = $compared['available'] ? $sum($rows, 'last_year') : null;
        $lastYearMonth = $comparedMonth['available'] ? $sum($rows, 'last_year_month') : null;
        $sales = $sum($rows, 'sales');
        $invoices = $sum($rows, 'invoices');

        $total = [
            'name' => 'Total general',
            'sales' => $sales,
            'invoices' => $invoices,
            'ticket' => $invoices > 0 ? round($sales / $invoices) : null,
            // Sin promedio si a alguna tienda le faltan los pares (datos guardados antes de que se contaran)
            'units_per_ticket' => $invoices > 0 && !in_array(null, array_column(array_filter($rows, fn ($row) => $row['invoices'] > 0), 'units'), true)
                ? round($sum($rows, 'units') / $invoices, 1) : null,
            'budget' => $totalBudget,
            'difference' => $totalBudget !== null ? $budgetedSales - $totalBudget : null,
            'percent' => $totalBudget ? round($budgetedSales * 100 / $totalBudget, 1) : null,
            'budget_month' => $totalMonth,
            'percent_month' => $totalMonth ? round($budgetedSales * 100 / $totalMonth, 1) : null,
            'last_year' => $lastYear,
            'growth' => $lastYear > 0 ? round(($sales / $lastYear - 1) * 100, 1) : null,
            'last_year_month' => $lastYearMonth,
            // Lo que llevaba el mes base de las tiendas mostradas (cuadra con sus dos columnas)
            'share' => $lastYear > 0 && $lastYearMonth > 0 ? round($lastYear * 100 / $lastYearMonth, 1) : null,
            'projection' => $projected ? $sum($projected, 'projection') : null,
            // Lo proyectado frente al presupuesto del mes, solo de las tiendas que tienen las dos cosas
            'projection_percent' => $projectedBudgeted && $sum($projectedBudgeted, 'budget_month') > 0 ? round($sum($projectedBudgeted, 'projection') * 100 / $sum($projectedBudgeted, 'budget_month'), 1) : null,
        ];

        return [
            'date' => $cut->toDateString(),
            'month' => $month,
            'day' => $cut->day,
            'days_in_month' => $cut->daysInMonth,
            'is_today' => $isToday,
            'clock' => $clock ? substr($clock, 0, 5) : null,
            'updated_at' => $today['updated_at'] ?? $current['updated_at'],
            'next_in' => $isToday ? $this->sales->secondsToRefresh() : null,
            'has_budget' => $totalBudget !== null,
            'today_share' => round($todayShare * 100, 2),
            'combined_share' => $combinedShare ? round($combinedShare * 100, 1) : null,
            'base' => [
                'month' => $baseMonth,
                'is_last_year' => $baseMonth === $cut->copy()->subYearNoOverflow()->format('Y-m'),
                'last_day' => $compared['last_day'],
                'until_clock' => $baseClock !== null,
                'available' => $compared['available'] && $comparedMonth['available'],
                'reason' => $compared['reason'] ?? $comparedMonth['reason'] ?? null,
            ],
            'options' => collect($all)->map(fn ($name, $id) => ['id' => $id, 'label' => SiigoSalesWarehousesService::label($id, $name)])->values()->all(),
            'stores' => $rows,
            'total' => $total,
        ];
    }

    private function row(string $name, array $current, ?float $budget, ?float $budgetMonth, ?float $lastYear, ?float $lastYearMonth): array
    {
        $sales = round($current['sales']);
        $invoices = (int) $current['invoices'];
        $units = empty($current['units_missing']) ? (int) ($current['units'] ?? 0) : null;
        // Qué parte del mes ya llevaba el mes comparado a esta misma fecha y hora
        $share = $lastYear > 0 && $lastYearMonth > 0 ? $lastYear / $lastYearMonth : null;
        $projection = $share ? round($sales / $share) : null;

        return [
            'name' => $name,
            'sales' => $sales,
            'invoices' => $invoices,
            'ticket' => $invoices > 0 ? round($sales / $invoices) : null,
            'units' => $units,
            'units_per_ticket' => $invoices > 0 && $units !== null ? round($units / $invoices, 1) : null,
            'budget' => $budget === null ? null : round($budget),
            // Superávit si es positivo, déficit si es negativo
            'difference' => $budget === null ? null : round($sales - $budget),
            'percent' => $budget ? round($sales * 100 / $budget, 1) : null,
            'budget_month' => $budgetMonth === null ? null : round($budgetMonth),
            'percent_month' => $budgetMonth ? round($sales * 100 / $budgetMonth, 1) : null,
            'last_year' => $lastYear === null ? null : round($lastYear),
            'growth' => $lastYear > 0 ? round(($sales / $lastYear - 1) * 100, 1) : null,
            'last_year_month' => $lastYearMonth === null ? null : round($lastYearMonth),
            'share' => $share ? round($share * 100, 1) : null,
            'projection' => $projection,
            'projection_percent' => $projection !== null && $budgetMonth ? round($projection * 100 / $budgetMonth, 1) : null,
        ];
    }

    /** Presupuesto del día 1 al día de corte; el del día de corte, solo la parte que le toca a esta hora. Sin presupuesto, null. */
    private function budgetUntil(?array $days, Carbon $cut, float $todayShare): ?float
    {
        if (!$days) {
            return null;
        }

        $total = 0.0;

        for ($date = $cut->copy()->startOfMonth(); $date->lte($cut); $date->addDay()) {
            $amount = (float) ($days[$date->toDateString()]['amount'] ?? 0);
            $total += $date->isSameDay($cut) ? $amount * $todayShare : $amount;
        }

        return $total;
    }

    private function budgetMonth(?array $days): ?float
    {
        return $days ? (float) array_sum(array_column($days, 'amount')) : null;
    }

    /**
     * Venta por bodega de un mes, del día 1 al día de corte (o al último del mes si tiene menos); el día de corte, hasta la
     * hora dada. $today son los datos ya consultados de hoy, para no pedirlos dos veces.
     */
    private function period(string $month, int $cutDay, ?string $clock, ?array $today = null): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $lastDay = min($cutDay, $start->daysInMonth);
        $synced = $this->sales->hasMonth($month);
        $period = ['month' => $month, 'last_day' => $lastDay, 'available' => true, 'stores' => [], 'updated_at' => null];

        if ($start->isFuture()) {
            return ['available' => false, 'reason' => 'future'] + $period;
        }

        // Un mes viejo que no se sincronizó tendría que consultarse día por día en Siigo: no se hace desde aquí
        if (!$synced && $start->lt(now()->subDays(self::LOOSE_DAYS)->startOfMonth())) {
            return ['available' => false, 'reason' => 'not_synced'] + $period;
        }

        $moved = config('siigo.sales_compliance.moved_warehouses');
        $days = $synced ? $this->sales->month($month) : [];
        $period['updated_at'] = $synced ? $this->sales->monthSavedAt($month) : null;

        for ($day = 1; $day <= $lastDay; $day++) {
            $date = $start->copy()->day($day);

            if ($date->isFuture()) {
                break;
            }

            if ($synced) {
                $movements = $days[$date->toDateString()] ?? [];
            } else {
                $data = $today && $date->isToday() ? $today : $this->sales->day($date->toDateString());
                $movements = $data['movements'];
                $period['updated_at'] = $data['updated_at'];
            }

            foreach ($movements as $movement) {
                // El día de corte, solo hasta la misma hora
                if ($clock && $day === $lastDay && strcmp($movement[0], $clock) > 0) {
                    continue;
                }

                $warehouse = $moved[$movement[1]] ?? $movement[1];
                $period['stores'][$warehouse]['sales'] = ($period['stores'][$warehouse]['sales'] ?? 0) + $movement[2];
                $period['stores'][$warehouse]['invoices'] = ($period['stores'][$warehouse]['invoices'] ?? 0) + $movement[3];

                // Pares de las facturas; si alguna se guardó antes de que se contaran, no se puede sacar el promedio
                if ($movement[3] > 0) {
                    $period['stores'][$warehouse]['units'] = ($period['stores'][$warehouse]['units'] ?? 0) + ($movement[6] ?? 0);
                    $period['stores'][$warehouse]['units_missing'] = ($period['stores'][$warehouse]['units_missing'] ?? false) || !array_key_exists(6, $movement);
                }
            }
        }

        return $period;
    }
}
