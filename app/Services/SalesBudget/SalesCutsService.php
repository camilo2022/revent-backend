<?php

namespace App\Services\SalesBudget;

use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Cortes 360 del mes por tienda: cuántas facturas 360 hizo cada tienda en cada corte y cuánto suman (la regla del reporte de
 * facturación 360, ver SiigoSalesCacheService::score360()). Las ventas cuentan por bodega, igual que el cumplimiento del día.
 *
 * Los cortes terminan el mismo día de la semana en que cae el último día del mes y duran 7 días; el primero va del 1 al
 * primero de esos días que deje al menos 7 días (entre el 7 y el 13), para que no quede un corte suelto de pocos días.
 *
 * El Top 10 de asesoras de cada corte (concurso del mes) ordena por la suma 360; los empates quedan marcados, con la venta
 * del mes de cada una, porque el desempate oficial (presupuesto individual) todavía no está cargado.
 */
class SalesCutsService
{
    /** Días que la caché guarda sueltos los días de un mes no sincronizado (igual que SiigoSalesCacheService). */
    private const LOOSE_DAYS = 60;

    public function __construct(
        private SiigoSalesCacheService $sales,
        private SiigoSalesWarehousesService $warehouses,
        private SiigoClient $client
    ) {
    }

    /** Cortes de un mes: [['number', 'from', 'to', 'days'], ...] con fechas Y-m-d. */
    public static function cuts(string $month): array
    {
        $start = Carbon::createFromFormat('!Y-m', $month);
        $last = $start->copy()->endOfMonth()->startOfDay();
        // Primer cierre: el día entre el 7 y el 13 que cae el mismo día de la semana que el último del mes
        $end = $start->copy()->day(7);

        while ($end->dayOfWeek !== $last->dayOfWeek) {
            $end->addDay();
        }

        $cuts = [];
        $from = $start->copy();

        while ($from->lte($last)) {
            $cuts[] = ['number' => count($cuts) + 1, 'from' => $from->toDateString(), 'to' => $end->toDateString(), 'days' => $from->diffInDays($end) + 1];
            $from = $end->copy()->addDay();
            $end = $from->copy()->addDays(6);
        }

        return $cuts;
    }

    /** @param int[] $only tiendas a mostrar (vacío = todas); el total es solo de ellas */
    public function month(string $date, array $only = []): array
    {
        $cut = Carbon::parse($date)->startOfDay();
        $month = $cut->format('Y-m');
        $start = $cut->copy()->startOfMonth();
        $isCurrent = $cut->isSameMonth(now());
        $all = $this->warehouses->all();
        $warehouses = array_intersect_key($all, array_flip($only)) ?: $all;
        $synced = $this->sales->hasMonth($month);

        // Un mes viejo que no se sincronizó tendría que consultarse día por día en Siigo: no se hace desde aquí
        if (!$synced && $start->lt(now()->subDays(self::LOOSE_DAYS)->startOfMonth())) {
            throw new \DomainException('Ese mes no está sincronizado: no se pueden armar sus cortes desde aquí. Elige un mes más reciente.');
        }

        $today = now()->toDateString();
        $cuts = array_map(fn ($c) => $c + [
            'state' => $c['to'] < $today ? 'cerrado' : ($c['from'] <= $today ? 'en curso' : 'pendiente'),
        ], self::cuts($month));
        $moved = config('siigo.sales_compliance.moved_warehouses');
        $days = $synced ? $this->sales->month($month) : [];
        $updatedAt = $synced ? $this->sales->monthSavedAt($month) : null;
        $clock = null;
        // [bodega][corte] => [puntos, facturas 360, facturas, datos completos]
        $cells = [];
        $known = true;
        // [vendedor] => ['cuts' => [corte => [puntos, facturas 360, facturas]], 'sales' => venta del mes, 'stores' => [bodega => facturas]]
        $sellers = [];
        $sellersKnown = true;

        for ($day = $start->copy(); $day->isSameMonth($start) && !$day->isFuture(); $day->addDay()) {
            $date = $day->toDateString();

            if ($synced) {
                $movements = $days[$date] ?? [];
            } else {
                $data = $this->sales->day($date);
                $movements = $data['movements'];
                $updatedAt = $data['updated_at'];
                $clock = $day->isToday() ? Carbon::parse($data['updated_at'])->format('H:i') : $clock;
            }

            $index = $this->cutOf($cuts, $date);

            foreach ($movements as $movement) {
                $warehouse = $moved[$movement[1]] ?? $movement[1];
                $seller = (int) ($movement[8] ?? 0);

                if (!array_key_exists(8, $movement)) {
                    $sellersKnown = false;
                } elseif ($seller && isset($warehouses[$warehouse])) {
                    // La venta del mes de la asesora resta sus devoluciones; solo cuentan las ventas en tiendas
                    $sellers[$seller]['sales'] = ($sellers[$seller]['sales'] ?? 0) + $movement[2];

                    if ($movement[3] > 0) {
                        $sellers[$seller]['stores'][$warehouse] = ($sellers[$seller]['stores'][$warehouse] ?? 0) + 1;
                        $entry = &$sellers[$seller]['cuts'][$index];
                        $entry ??= ['score' => 0.0, 'count360' => 0, 'invoices' => 0];
                        $entry['invoices']++;

                        if (($movement[7] ?? 0) > 0) {
                            $entry['score'] += $movement[7];
                            $entry['count360']++;
                        }

                        unset($entry);
                    }
                }

                if ($movement[3] <= 0) {
                    continue;
                }

                $cell = &$cells[$warehouse][$index];
                $cell ??= ['score' => 0.0, 'count360' => 0, 'invoices' => 0];
                $cell['invoices'] += $movement[3];

                // Guardado antes de que se calculara el 360: no se puede contar
                if (!array_key_exists(7, $movement)) {
                    $known = false;
                } elseif ($movement[7] > 0) {
                    $cell['score'] += $movement[7];
                    $cell['count360']++;
                }

                unset($cell);
            }
        }

        $rows = [];
        $order = array_flip(config('siigo.sales_compliance.store_order'));

        foreach ($warehouses as $id => $name) {
            $rows[] = $this->row(SiigoSalesWarehousesService::label($id, $name), $cells[$id] ?? [], $cuts) + ['id' => $id, 'store' => $name];
        }

        usort($rows, fn ($a, $b) => [$order[$a['id']] ?? PHP_INT_MAX, $a['store']] <=> [$order[$b['id']] ?? PHP_INT_MAX, $b['store']]);

        $totals = [];
        foreach ($cuts as $i => $c) {
            foreach (array_keys($warehouses) as $id) {
                foreach (['score', 'count360', 'invoices'] as $key) {
                    $totals[$i][$key] = ($totals[$i][$key] ?? 0) + ($cells[$id][$i][$key] ?? 0);
                }
            }
        }

        return [
            'date' => $cut->toDateString(),
            'month' => $month,
            'is_current' => $isCurrent,
            'clock' => $clock,
            'updated_at' => $updatedAt,
            'next_in' => $isCurrent ? $this->sales->secondsToRefresh() : null,
            // Si algún día se guardó antes de calcular el 360, los cortes de ese mes salen incompletos
            'complete' => $known,
            'cuts' => $cuts,
            'options' => collect($all)->map(fn ($name, $id) => ['id' => $id, 'label' => SiigoSalesWarehousesService::label($id, $name)])->values()->all(),
            'stores' => $rows,
            'total' => $this->row('Total general', $totals, $cuts),
            'sellers_complete' => $sellersKnown,
            'prizes' => config('siigo.sales_compliance.prizes_360', []),
            // Ranking de asesoras por corte y del mes completo (índice 'month')
            'rankings' => $sellersKnown ? $this->rankings($sellers, $cuts, $all) : [],
        ];
    }

    /** Asesoras ordenadas por suma 360 en cada corte; los 10 primeros con su premio y los empates marcados. */
    private function rankings(array $sellers, array $cuts, array $stores): array
    {
        $names = $this->sellerNames();
        $prizes = config('siigo.sales_compliance.prizes_360', []);
        $rankings = [];

        foreach (array_merge(array_keys($cuts), ['month']) as $key) {
            $list = [];

            foreach ($sellers as $id => $seller) {
                $cells = $key === 'month' ? array_values($seller['cuts'] ?? []) : [($seller['cuts'][$key] ?? null)];
                $score = array_sum(array_map(fn ($c) => $c['score'] ?? 0, $cells));
                $count = array_sum(array_map(fn ($c) => $c['count360'] ?? 0, $cells));

                if ($score <= 0) {
                    continue;
                }

                $storeCounts = $seller['stores'] ?? [];
                arsort($storeCounts);
                $store = array_key_first($storeCounts);

                $list[] = [
                    'id' => $id,
                    'name' => $names[$id] ?? "Vendedor {$id}",
                    'store' => $store !== null ? SiigoSalesWarehousesService::label($store, $stores[$store] ?? '') : null,
                    'score' => round($score, 1),
                    'count360' => $count,
                    'invoices' => array_sum(array_map(fn ($c) => $c['invoices'] ?? 0, $cells)),
                    'month_sales' => round($seller['sales'] ?? 0),
                ];
            }

            usort($list, fn ($a, $b) => $b['score'] <=> $a['score'] ?: $b['count360'] <=> $a['count360'] ?: strcmp($a['name'], $b['name']));
            $scores = array_count_values(array_map(fn ($r) => (string) $r['score'], $list));

            foreach ($list as $i => &$row) {
                $row['position'] = $i + 1;
                $row['prize'] = $prizes[$i] ?? null;
                // Empate: otra asesora tiene la misma suma 360 (el desempate oficial es el presupuesto individual)
                $row['tie'] = $scores[(string) $row['score']] > 1;
            }
            unset($row);

            $rankings[$key] = $list;
        }

        return $rankings;
    }

    /** Nombres de los vendedores de Siigo, guardados por medio día para no pedirlos en cada consulta. */
    private function sellerNames(): array
    {
        try {
            return Cache::remember('SIIGO:SELLERS:NAMES', now()->addHours(12), fn () => collect($this->client->paginate(config('siigo.endpoints.api.users'), ['page_size' => 100]))
                ->mapWithKeys(fn ($u) => [(int) $u['id'] => mb_convert_case(trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')), MB_CASE_TITLE)])
                ->all());
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    private function cutOf(array $cuts, string $date): int
    {
        foreach ($cuts as $i => $c) {
            if ($date >= $c['from'] && $date <= $c['to']) {
                return $i;
            }
        }

        return array_key_last($cuts);
    }

    private function row(string $name, array $cells, array $cuts): array
    {
        $values = [];

        foreach ($cuts as $i => $c) {
            $cell = $cells[$i] ?? ['score' => 0.0, 'count360' => 0, 'invoices' => 0];
            $values[] = $c['state'] === 'pendiente' ? null : [
                'score' => round($cell['score'], 1),
                'count360' => (int) $cell['count360'],
                'invoices' => (int) $cell['invoices'],
                // Qué parte de las facturas del corte fue 360
                'percent' => $cell['invoices'] > 0 ? round($cell['count360'] * 100 / $cell['invoices'], 1) : null,
            ];
        }

        $score = array_sum(array_map(fn ($v) => $v['score'] ?? 0, $values));
        $count = array_sum(array_map(fn ($v) => $v['count360'] ?? 0, $values));
        $invoices = array_sum(array_map(fn ($v) => $v['invoices'] ?? 0, $values));

        return [
            'name' => $name,
            'cuts' => $values,
            'score' => round($score, 1),
            'count360' => $count,
            'invoices' => $invoices,
            'percent' => $invoices > 0 ? round($count * 100 / $invoices, 1) : null,
        ];
    }
}
