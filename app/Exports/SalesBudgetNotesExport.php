<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

/** Hoja "observaciones": qué es cada columna y cómo se llena el formato. No se lee al cargar el archivo. */
class SalesBudgetNotesExport implements FromArray, WithColumnWidths, WithEvents, WithHeadings, WithTitle
{
    public const TITLE = 'observaciones';

    public function __construct(private string $month, private string $baseMonth, private bool $loaded = false)
    {
    }

    public function headings(): array
    {
        return ['hoja', 'columna', 'qué es', '¿se llena?'];
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function columnWidths(): array
    {
        return ['A' => 16, 'B' => 24, 'C' => 88, 'D' => 14];
    }

    public function array(): array
    {
        $before = substr($this->baseMonth, 0, 4);
        $year = substr($this->month, 0, 4);

        $rows = [
            ['presupuesto', 'mes', 'Mes del presupuesto. Ya viene listo, no cambiarlo.', 'No'],
            ['presupuesto', 'bodega', 'Tienda. Si una tienda no lleva presupuesto este mes, borrar la fila completa.', 'No'],
            ['presupuesto', "venta_{$this->baseMonth}", "Lo que vendió la tienda en ese mes del {$before}, con IVA y descontando devoluciones.", 'No'],
            ['presupuesto', 'presupuesto_total', 'Lo que debe vender la tienda en todo el mes. Escribir el valor completo, sin puntos. Ejemplo: 40000000', 'SÍ'],
            ['presupuesto', 'variacion', "Cuánto sube o baja el presupuesto frente a lo que vendió en el {$before}.", 'No'],
            ['presupuesto', 'suma_de_los_dias', 'Suma del presupuesto de todos los días. Debe dar lo mismo que presupuesto_total (puede variar en unos pesos).', 'No'],
            ['dias', 'bodega', 'Tienda.', 'No'],
            ['dias', "fecha_{$before} y dia_{$before}", "La misma fecha del {$before} y el día de la semana en que cayó.", 'No'],
            ['dias', "venta_{$before}", "Lo que vendió la tienda ese día del {$before}.", 'No'],
            ['dias', "porcentaje_{$before}", "Qué parte de la venta del mes hizo la tienda ese día del {$before}. Si la tienda no tenía ventas todo el mes, va el promedio de las demás.", 'No'],
            ['dias', "fecha_{$year} y dia_{$year}", 'Día al que se le pone presupuesto. Ojo: no cae el mismo día de la semana que el año pasado.', 'No'],
            ['dias', 'porcentaje_nuevo', 'Solo si se quiere cambiar ese día. Ejemplo: 5%. Si se deja vacío, se calcula solo.', 'Opcional'],
            ['dias', 'porcentaje_final', "El porcentaje que le queda al día: el que se escribió o, si está vacío, el del {$before} ajustado para que el mes sume 100%.", 'No'],
            ['dias', 'presupuesto_dia', 'Lo que debe vender la tienda ese día: porcentaje_final por presupuesto_total. Sale en $0 mientras no se escriba el presupuesto_total.', 'No'],
            ['', '', '', ''],
            ['Tener en cuenta', '', '', ''],
            ['1', '', 'Solo se escribe en las columnas amarillas.', ''],
            ['2', '', 'Al cambiar un día, los demás de esa tienda se acomodan solos. El total de la tienda no cambia.', ''],
            ['3', '', 'Revisar festivos, quincenas, Día de la Madre y Navidad: casi siempre hay que ajustarlos a mano.', ''],
            ['4', '', 'Si la tienda no abre un día, escribir 0% en porcentaje_nuevo.', ''],
            ['5', '', 'No cambiar los nombres de las columnas ni de las hojas.', ''],
        ];

        if ($this->loaded) {
            // El mes ya tenía presupuesto: la plantilla sale con él
            $rows[3][2] .= ' Si la tienda ya tenía presupuesto cargado, sale escrito: cambiarlo solo si hace falta.';
            $rows[9] = ['dias', SalesBudgetDaysExport::LOADED, "El porcentaje que tiene hoy cada día en el presupuesto cargado. Si una tienda no tenía presupuesto, va lo que hizo ese día del {$before} (o el promedio de las demás si no tenía ventas).", 'No'];
            $rows[12][2] = 'El porcentaje que le queda al día: el que se escribió o, si está vacío, el cargado ajustado para que el mes sume 100%.';
            $rows[] = ['6', '', 'Esta plantilla trae el presupuesto que ya está cargado. Si se vuelve a cargar sin cambios, queda igual. A las tiendas que salen sin presupuesto_total hay que escribirles el total o borrar su fila.', ''];
        }

        return $rows;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $end = $sheet->getHighestDataRow();

                SalesBudgetStyle::header($sheet, 'D');
                $sheet->getStyle("A2:D{$end}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
                $sheet->getStyle("D2:D{$end}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $sheet->getStyle("B2:B{$end}")->getFont()->setBold(true);
                SalesBudgetStyle::input($sheet, 'A5:D5');  // presupuesto_total
                SalesBudgetStyle::input($sheet, 'A13:D13'); // porcentaje_nuevo
                $sheet->getStyle('A17')->getAlignment()->setWrapText(false);
                $sheet->getStyle('A17')->getFont()->setBold(true)->setSize(12);
                $sheet->getStyle("A18:A{$end}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            },
        ];
    }
}
