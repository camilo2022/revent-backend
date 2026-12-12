<?php

namespace App\Services\SalesBudget;

use App\Exports\SalesBudgetMultiSheetExport;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;

/** Datos de la plantilla del presupuesto: las ventas del mismo mes del año anterior, por tienda y por día. */
class SalesBudgetTemplateService
{
    /** Días con venta que le pueden faltar a una tienda para que su historia todavía sirva. */
    private const MISSING_DAYS = 3;

    public function __construct(private SiigoSalesCacheService $sales, private SiigoSalesWarehousesService $warehouses)
    {
    }

    /** Mes del año anterior del que salen las ventas. */
    public static function baseMonth(string $month): string
    {
        return Carbon::createFromFormat('!Y-m', $month)->subYearNoOverflow()->format('Y-m');
    }

    /**
     * Excel de la plantilla, de una tienda o de todas.
     *
     * @return array{name:string,store:?string,content:string}|null null si la tienda no existe
     */
    public function file(string $month, ?int $warehouse): ?array
    {
        $stores = $this->build($month);
        $name = "presupuesto_ventas_{$month}";
        $label = null;

        if ($warehouse) {
            $stores = array_values(array_filter($stores, fn ($store) => $store['id'] === $warehouse));

            if (!$stores) {
                return null;
            }

            $label = SiigoSalesWarehousesService::label($warehouse, $stores[0]['name']);
            $name .= '_' . Str::slug($stores[0]['name'], '_');
        }

        $export = new SalesBudgetMultiSheetExport($month, self::baseMonth($month), $stores);

        return ['name' => "{$name}.xlsx", 'store' => $label, 'content' => Excel::raw($export, Format::XLSX)];
    }

    /**
     * @return array<int,array{id:int,name:string,total:float,has_history:bool,days:array}> una entrada por tienda; cada día trae
     *         base_date, sales, percent (null si se calcula en el Excel), same_weekday (porcentaje) y date
     */
    public function build(string $month): array
    {
        $base = Carbon::createFromFormat('!Y-m', self::baseMonth($month));
        $target = Carbon::createFromFormat('!Y-m', $month);
        $totals = $this->sales->monthTotals($base->format('Y-m'));
        $warehouses = $this->warehouses->all();

        $openDays = collect($warehouses)->keys()
            ->flatMap(fn ($id) => array_keys(array_filter($totals[$id] ?? [], fn ($amount) => $amount > 0)))
            ->unique()
            ->count();

        // Tiendas con el mes completo: de ellas sale el porcentaje promedio para las que no tienen historia
        $complete = collect($warehouses)->keys()
            ->filter(fn ($id) => count(array_filter($totals[$id] ?? [], fn ($amount) => $amount > 0)) >= max(1, $openDays - self::MISSING_DAYS))
            ->all();

        $average = [];

        foreach ($complete as $id) {
            foreach ($totals[$id] as $date => $amount) {
                $average[$date] = ($average[$date] ?? 0) + max(0, $amount);
            }
        }

        $stores = [];

        foreach ($warehouses as $id => $name) {
            $hasHistory = in_array($id, $complete, true);
            $weights = $hasHistory ? array_map(fn ($amount) => max(0, $amount), $totals[$id]) : $average;
            $sum = array_sum($weights);
            // Un día que no existió el año anterior (29 de febrero) toma el promedio del mes
            $mean = $sum > 0 ? $sum / $base->daysInMonth : 1;

            $sameWeekday = [];
            $days = [];

            for ($day = 1; $day <= $target->daysInMonth; $day++) {
                $date = $target->copy()->day($day);
                $baseDate = $day <= $base->daysInMonth ? $base->copy()->day($day)->toDateString() : null;
                $sameWeekday[$day] = $sum > 0 ? ($weights[$this->sameWeekday($date, $base)] ?? 0) : 1;

                $days[$day] = [
                    'date' => $date->toDateString(),
                    'base_date' => $baseDate,
                    'sales' => $baseDate ? round($totals[$id][$baseDate] ?? 0) : null,
                    'weight' => $baseDate && $sum > 0 ? ($weights[$baseDate] ?? 0) : $mean,
                ];
            }

            $weightSum = array_sum(array_column($days, 'weight'));
            $weekdaySum = array_sum($sameWeekday);

            foreach ($days as $day => &$row) {
                // Con historia el porcentaje se calcula en el Excel sobre la venta; sin ella va el promedio ya escrito
                $row['percent'] = $hasHistory && $row['base_date'] ? null : ($weightSum > 0 ? $row['weight'] / $weightSum : 0);
                $row['same_weekday'] = $weekdaySum > 0 ? $sameWeekday[$day] / $weekdaySum : 0;
                unset($row['weight']);
            }
            unset($row);

            $stores[] = [
                'id' => $id,
                'name' => $name,
                'total' => round(array_sum($totals[$id] ?? [])),
                'has_history' => $hasHistory,
                'days' => array_values($days),
            ];
        }

        return $stores;
    }

    /** El mismo día de la semana un año antes (52 semanas), sin salirse del mes. */
    private function sameWeekday(Carbon $date, Carbon $base): string
    {
        $same = $date->copy()->subWeeks(52);

        while ($same->format('Y-m') > $base->format('Y-m')) {
            $same->subWeek();
        }

        while ($same->format('Y-m') < $base->format('Y-m')) {
            $same->addWeek();
        }

        return $same->toDateString();
    }
}
