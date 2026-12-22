<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;

/** Hoja "presupuesto": una fila por tienda; solo se escribe el total del mes (columna amarilla). */
class SalesBudgetTotalsExport implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithStrictNullComparison, WithTitle
{
    public const TITLE = 'presupuesto';

    public function __construct(private string $month, private string $baseMonth, private array $stores)
    {
    }

    public function headings(): array
    {
        return ['mes', 'bodega', "venta_{$this->baseMonth}", 'presupuesto_total', 'variacion', 'suma_de_los_dias'];
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function columnWidths(): array
    {
        return ['A' => 12, 'B' => 32, 'C' => 20, 'D' => 22, 'E' => 12, 'F' => 20];
    }

    public function array(): array
    {
        $days = "'" . SalesBudgetDaysExport::TITLE . "'!";
        $lastDay = array_sum(array_map(fn ($store) => count($store['days']), $this->stores)) + 1;
        $rows = [];

        foreach ($this->stores as $i => $store) {
            $r = $i + 2;

            $rows[] = [
                $this->month,
                SalesBudgetWarehousesExport::option($store),
                $store['total'],
                // Si ya hay presupuesto cargado, sale escrito para cambiarlo solo si hace falta
                $store['budget'] ?? null,
                "=IF(OR(C{$r}<=0,D{$r}=\"\"),\"\",D{$r}/C{$r}-1)",
                "=SUMIF({$days}\$A\$2:\$A\${$lastDay},B{$r},{$days}\$J\$2:\$J\${$lastDay})",
            ];
        }

        $end = count($this->stores) + 1;
        $rows[] = ['', 'TOTAL', "=SUM(C2:C{$end})", "=SUM(D2:D{$end})", '', "=SUM(F2:F{$end})"];

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $end = count($this->stores) + 1;
                $total = $end + 1;

                // El mes va como texto para que Excel no lo convierta en fecha
                for ($r = 2; $r <= $end; $r++) {
                    $sheet->setCellValueExplicit("A{$r}", $this->month, DataType::TYPE_STRING);
                }

                $sheet->getStyle("A2:A{$end}")->getNumberFormat()->setFormatCode('@');
                $sheet->getStyle("C2:D{$total}")->getNumberFormat()->setFormatCode('$ #,##0');
                $sheet->getStyle("F2:F{$total}")->getNumberFormat()->setFormatCode('$ #,##0');
                $sheet->getStyle("E2:E{$end}")->getNumberFormat()->setFormatCode('0.0%');
                $sheet->getStyle("A{$total}:F{$total}")->getFont()->setBold(true);

                $warehouses = new DataValidation();
                $warehouses->setType(DataValidation::TYPE_LIST)
                    ->setErrorStyle(DataValidation::STYLE_STOP)
                    ->setAllowBlank(true)
                    ->setShowErrorMessage(true)
                    ->setShowDropDown(true)
                    ->setErrorTitle('Bodega no válida')
                    ->setError('Elige una bodega de la lista.')
                    ->setFormula1("'" . SalesBudgetWarehousesExport::TITLE . "'!\$A\$2:\$A\${$end}");
                $sheet->setDataValidation("B2:B{$end}", $warehouses);

                SalesBudgetStyle::header($sheet, 'F');
                SalesBudgetStyle::input($sheet, "D2:D{$end}");
            },
        ];
    }
}
