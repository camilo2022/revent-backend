<?php

namespace App\Exports;

use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Shared\Date;

/**
 * Hoja "dias": una fila por tienda y día, con la venta del año anterior al lado.
 * Solo se escribe en "porcentaje_nuevo" (amarillo) los días que se quieran cambiar: los demás se reparten lo que falta
 * para el 100% según su peso del año anterior.
 */
class SalesBudgetDaysExport implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    public const TITLE = 'dias';

    public function __construct(private string $month, private string $baseMonth, private array $stores)
    {
    }

    public function headings(): array
    {
        $before = substr($this->baseMonth, 0, 4);
        $year = substr($this->month, 0, 4);

        return [
            'bodega', "fecha_{$before}", "dia_{$before}", "venta_{$before}", "porcentaje_{$before}", 'porcentaje_mismo_dia_semana',
            "fecha_{$year}", "dia_{$year}", 'porcentaje_nuevo', 'porcentaje_final', 'presupuesto_dia',
        ];
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function columnWidths(): array
    {
        return ['A' => 30, 'B' => 13, 'C' => 12, 'D' => 18, 'E' => 17, 'F' => 18, 'G' => 13, 'H' => 12, 'I' => 17, 'J' => 17, 'K' => 18];
    }

    public function array(): array
    {
        $end = $this->lastRow();
        $range = fn (string $column) => "\${$column}\$2:\${$column}\${$end}";
        // Peso de los días de la misma tienda que no tienen porcentaje escrito
        $free = fn (int $row) => "SUMPRODUCT(({$range('A')}=A{$row})*(1-ISNUMBER({$range('I')}))*{$range('E')})";
        $totals = "'" . SalesBudgetTotalsExport::TITLE . "'!";
        $lastStore = count($this->stores) + 1;
        $rows = [];
        $r = 1;

        foreach ($this->stores as $store) {
            foreach ($store['days'] as $day) {
                $r++;
                $base = $day['base_date'] ? Carbon::parse($day['base_date']) : null;
                $date = Carbon::parse($day['date']);

                $rows[] = [
                    SalesBudgetWarehousesExport::option($store),
                    $base ? Date::PHPToExcel($base) : '',
                    $base ? $base->locale('es')->dayName : '',
                    $day['sales'],
                    // Con historia, el peso del día sobre el total de la tienda; sin ella, el promedio de las demás tiendas
                    $day['percent'] ?? "=IF(SUMIF({$range('A')},A{$r},{$range('D')})<=0,0,MAX(0,D{$r})/SUMIF({$range('A')},A{$r},{$range('D')}))",
                    $day['same_weekday'],
                    Date::PHPToExcel($date),
                    $date->locale('es')->dayName,
                    null,
                    // Lo escrito manda; los demás días se reparten lo que falta para llegar al 100%
                    "=IF(ISNUMBER(I{$r}),I{$r},IF({$free($r)}<=0,0,E{$r}*(1-SUMIF({$range('A')},A{$r},{$range('I')}))/{$free($r)}))",
                    "=ROUND(J{$r}*SUMIF({$totals}\$B\$2:\$B\${$lastStore},A{$r},{$totals}\$D\$2:\$D\${$lastStore}),0)",
                ];
            }
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $end = $this->lastRow();

                foreach (['B', 'G'] as $column) {
                    $sheet->getStyle("{$column}2:{$column}{$end}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
                }

                foreach (['D', 'K'] as $column) {
                    $sheet->getStyle("{$column}2:{$column}{$end}")->getNumberFormat()->setFormatCode('$ #,##0');
                }

                foreach (['E', 'F', 'I', 'J'] as $column) {
                    $sheet->getStyle("{$column}2:{$column}{$end}")->getNumberFormat()->setFormatCode('0.00%');
                }

                $percent = new DataValidation();
                $percent->setType(DataValidation::TYPE_DECIMAL)
                    ->setOperator(DataValidation::OPERATOR_BETWEEN)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(true)
                    ->setShowErrorMessage(true)
                    ->setShowInputMessage(true)
                    ->setErrorTitle('Porcentaje no válido')
                    ->setError('Escribe un porcentaje entre 0% y 100%.')
                    ->setPromptTitle('Porcentaje nuevo')
                    ->setPrompt('Escríbelo solo si quieres cambiar este día. Los demás se ajustan solos para sumar 100%.')
                    ->setFormula1('0')
                    ->setFormula2('1');
                $sheet->setDataValidation("I2:I{$end}", $percent);

                SalesBudgetStyle::header($sheet, 'K');
                SalesBudgetStyle::input($sheet, "I2:I{$end}");
                $sheet->setAutoFilter("A1:K{$end}");
            },
        ];
    }

    private function lastRow(): int
    {
        return array_sum(array_map(fn ($store) => count($store['days']), $this->stores)) + 1;
    }
}
