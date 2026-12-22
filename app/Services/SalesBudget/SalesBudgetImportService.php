<?php

namespace App\Services\SalesBudget;

use App\Exports\SalesBudgetDaysExport;
use App\Exports\SalesBudgetTotalsExport;
use App\Services\Siigo\SiigoSalesWarehousesService;
use App\Support\WarehouseOption;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * Lee la plantilla del presupuesto y la revisa completa. El reparto por días se vuelve a calcular aquí con la misma regla
 * del Excel, para no depender de que el archivo traiga las fórmulas ya resueltas.
 */
class SalesBudgetImportService
{
    private const MAX_ERRORS = 50;
    private const TOLERANCE = 0.0005;

    public function __construct(private SiigoSalesWarehousesService $warehouses)
    {
    }

    /** @return array{month:?string,stores:array,errors:array<int,string>} */
    public function read(string $path): array
    {
        try {
            $reader = IOFactory::createReaderForFile($path);
            $reader->setLoadSheetsOnly([SalesBudgetTotalsExport::TITLE, SalesBudgetDaysExport::TITLE]);
            $book = $reader->load($path);
        } catch (\Throwable) {
            return $this->fail('No se pudo leer el archivo. Usa la plantilla que se descarga aquí.');
        }

        $totalsSheet = $book->getSheetByName(SalesBudgetTotalsExport::TITLE);
        $daysSheet = $book->getSheetByName(SalesBudgetDaysExport::TITLE);

        if (!$totalsSheet || !$daysSheet || (string) $totalsSheet->getCell('A1')->getValue() !== 'mes' || (string) $daysSheet->getCell('A1')->getValue() !== 'bodega') {
            return $this->fail('El archivo no es la plantilla del presupuesto: faltan las hojas "presupuesto" y "dias".');
        }

        $names = $this->warehouses->all();
        $warehouses = collect($names)->map(fn ($name, $id) => SiigoSalesWarehousesService::label($id, $name))->all();
        [$month, $totals, $errors] = $this->totals($totalsSheet, $warehouses);

        if ($month === null) {
            return ['month' => null, 'stores' => [], 'errors' => $errors];
        }

        [$days, $dayErrors] = $this->days($daysSheet, $month, $totals);
        $errors = [...$errors, ...$dayErrors];
        $stores = [];

        foreach ($totals as $id => $total) {
            [$distributed, $error] = $this->distribute($days[$id] ?? [], $total, $month);

            if ($error) {
                $errors[] = "{$warehouses[$id]}: {$error}";
                continue;
            }

            $stores[$id] = ['name' => $names[$id], 'total' => $total, 'days' => $distributed];
        }

        return ['month' => $month, 'stores' => $errors ? [] : $stores, 'errors' => array_slice($errors, 0, self::MAX_ERRORS)];
    }

    /** Hoja "presupuesto": mes y total de cada tienda. */
    private function totals(Worksheet $sheet, array $warehouses): array
    {
        $month = null;
        $totals = [];
        $errors = [];

        for ($r = 2; $r <= $sheet->getHighestDataRow(); $r++) {
            $warehouse = trim((string) $sheet->getCell("B{$r}")->getValue());
            $rowMonth = $this->month($sheet->getCell("A{$r}"));

            // Filas vacías y la fila del total
            if ($warehouse === '' || ($warehouse === 'TOTAL' && $rowMonth === null)) {
                continue;
            }

            $id = (int) WarehouseOption::id($warehouse);

            if (!isset($warehouses[$id])) {
                $errors[] = "Hoja presupuesto, fila {$r}: la bodega \"{$warehouse}\" no está en la lista.";
                continue;
            }

            if ($rowMonth === null) {
                $errors[] = "Hoja presupuesto, fila {$r}: el mes debe ir como AAAA-MM, por ejemplo 2027-01.";
                continue;
            }

            $month ??= $rowMonth;

            if ($rowMonth !== $month) {
                $errors[] = "Hoja presupuesto, fila {$r}: todas las filas deben ser del mismo mes ({$month}).";
            }

            if (isset($totals[$id])) {
                $errors[] = "Hoja presupuesto, fila {$r}: la bodega {$warehouses[$id]} está repetida.";
                continue;
            }

            $total = $this->number($sheet->getCell("D{$r}"));

            if ($total === null || $total <= 0) {
                $errors[] = "Hoja presupuesto, fila {$r}: falta el presupuesto total de {$warehouses[$id]}. Si no lleva presupuesto, borra la fila.";
            }

            $totals[$id] = (int) round($total ?? 0);
        }

        if (!$totals && !$errors) {
            $errors[] = 'La hoja presupuesto no tiene tiendas.';
        }

        return [$month, $totals, $errors];
    }

    /** Hoja "dias": peso del año anterior y porcentaje escrito de cada día, por tienda. */
    private function days(Worksheet $sheet, string $month, array $totals): array
    {
        $days = [];
        $errors = [];
        [$year, $before] = [(int) substr($month, 0, 4), (int) substr($month, 0, 4) - 1];
        // Las columnas se buscan por el nombre del encabezado, no por la letra
        $headings = array_flip(array_filter($sheet->rangeToArray('A1:' . $sheet->getHighestDataColumn() . '1', null, false, false, true)[1]));
        $columns = [];

        // La plantilla de un mes que ya tenía presupuesto trae el porcentaje cargado en lugar del del año anterior
        $weight = isset($headings[SalesBudgetDaysExport::LOADED]) ? SalesBudgetDaysExport::LOADED : "porcentaje_{$before}";

        foreach (['date' => "fecha_{$year}", 'sales' => "venta_{$before}", 'weight' => $weight, 'new' => 'porcentaje_nuevo', 'final' => 'porcentaje_final'] as $key => $heading) {
            if (!isset($headings[$heading])) {
                return [[], ["Hoja dias: falta la columna \"{$heading}\". Usa la plantilla de {$month} que se descarga aquí."]];
            }

            $columns[$key] = $headings[$heading];
        }

        for ($r = 2; $r <= $sheet->getHighestDataRow(); $r++) {
            $warehouse = trim((string) $sheet->getCell("A{$r}")->getValue());
            $id = (int) WarehouseOption::id($warehouse);

            // Las tiendas que se borraron de la hoja presupuesto no se tienen en cuenta
            if ($warehouse === '' || !isset($totals[$id])) {
                continue;
            }

            $serial = $this->number($sheet->getCell("{$columns['date']}{$r}"));
            $date = $serial ? Carbon::instance(Date::excelToDateTimeObject($serial))->toDateString() : null;

            if (!$date || substr($date, 0, 7) !== $month) {
                $errors[] = "Hoja dias, fila {$r}: la fecha no es del mes {$month}.";
                continue;
            }

            if (isset($days[$id][$date])) {
                $errors[] = "Hoja dias, fila {$r}: {$warehouse} tiene repetido el día {$date}.";
                continue;
            }

            // También vale si escribieron el porcentaje encima de la fórmula de "porcentaje_final"
            $fixed = $this->number($sheet->getCell("{$columns['new']}{$r}")) ?? $this->typed($sheet->getCell("{$columns['final']}{$r}"));

            if ($fixed !== null && ($fixed < 0 || $fixed > 1)) {
                $errors[] = "Hoja dias, fila {$r}: el porcentaje de {$warehouse} debe estar entre 0% y 100%.";
                continue;
            }

            $days[$id][$date] = [
                'sales' => max(0, $this->number($sheet->getCell("{$columns['sales']}{$r}")) ?? 0),
                'weight' => $this->typed($sheet->getCell("{$columns['weight']}{$r}")),
                'fixed' => $fixed,
            ];
        }

        return [$days, $errors];
    }

    /** Reparte el total entre los días: lo escrito manda y el resto se divide según el peso del año anterior. */
    private function distribute(array $days, int $total, string $month): array
    {
        $expected = Carbon::createFromFormat('!Y-m', $month)->daysInMonth;

        if (count($days) !== $expected) {
            return [[], 'la hoja dias tiene ' . count($days) . " días y el mes tiene {$expected}."];
        }

        ksort($days);
        $sales = array_sum(array_column($days, 'sales'));
        $weights = array_map(fn ($day) => $day['weight'] ?? ($sales > 0 ? $day['sales'] / $sales : 0), $days);
        $fixed = array_filter(array_column($days, 'fixed'), fn ($value) => $value !== null);
        $fixedSum = array_sum($fixed);
        $freeWeight = array_sum(array_filter($weights, fn ($date) => $days[$date]['fixed'] === null, ARRAY_FILTER_USE_KEY));

        if ($fixedSum > 1 + self::TOLERANCE) {
            return [[], 'los porcentajes escritos suman ' . $this->percent($fixedSum) . ', más del 100%.'];
        }

        if ($freeWeight <= 0 && abs($fixedSum - 1) > self::TOLERANCE) {
            return [[], 'los porcentajes suman ' . $this->percent($fixedSum) . ' y deben sumar 100%.'];
        }

        $result = [];
        $assigned = 0;
        $biggest = null;

        foreach ($days as $date => $day) {
            $percent = $day['fixed'] ?? ($freeWeight > 0 ? $weights[$date] * max(0, 1 - $fixedSum) / $freeWeight : 0);
            $amount = (int) round($total * $percent);
            $assigned += $amount;
            $result[$date] = ['percent' => round($percent, 6), 'amount' => $amount];

            if ($biggest === null || $amount > $result[$biggest]['amount']) {
                $biggest = $date;
            }
        }

        // Los pesos que sobran o faltan por redondeo van al día más grande: los días suman exacto el total
        $result[$biggest]['amount'] += $total - $assigned;

        return [$result, null];
    }

    private function month(Cell $cell): ?string
    {
        $value = $cell->getValue();

        // Si Excel lo convirtió en fecha
        if (is_numeric($value) && $value > 20000) {
            return Date::excelToDateTimeObject($value)->format('Y-m');
        }

        $value = trim((string) $value);

        return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) ? $value : null;
    }

    /** Número de la celda, aunque venga de una fórmula escrita por la persona (ej. =30000000*1,1). */
    private function number(Cell $cell): ?float
    {
        $value = $cell->getValue();

        if ($cell->isFormula()) {
            $value = $cell->getOldCalculatedValue() ?? rescue(fn () => $cell->getCalculatedValue(), null, false);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /** Número solo si está escrito directamente (no la fórmula de la plantilla). */
    private function typed(Cell $cell): ?float
    {
        $value = $cell->getValue();

        return !$cell->isFormula() && is_numeric($value) ? (float) $value : null;
    }

    private function percent(float $value): string
    {
        return number_format($value * 100, 2, ',', '.') . '%';
    }

    private function fail(string $message): array
    {
        return ['month' => null, 'stores' => [], 'errors' => [$message]];
    }
}
