<?php

namespace App\Exports\Support;

use App\Exports\Contracts\StreamsXlsx;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Options;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Escribe un exporte .xlsx fila a fila directamente al disco. PhpSpreadsheet (Maatwebsite) guarda cada celda en memoria
 * (~1 KB por celda): un mes del reporte 360 son millones de celdas y llegó a 2 GB, lo que hizo que el sistema matara
 * el worker. Aquí la memoria no crece con el número de filas: cada fila se escribe y se descarta.
 */
class XlsxStreamWriter
{
    /** Formato contable en dólares: el mismo que usaban las columnas de valores con Maatwebsite. */
    public const ACCOUNTING = '_("$"* #,##0.00_);_("$"* \(#,##0.00\);_("$"* "-"??_);_(@_)';

    public static function write(StreamsXlsx $export, string $path): void
    {
        $writer = new Writer(new Options());
        $writer->openToFile($path);

        try {
            foreach (array_values($export->streamSheets()) as $position => $sheet) {
                if ($position > 0) {
                    $writer->addNewSheetAndMakeItCurrent();
                }

                $writer->getCurrentSheet()->setName(mb_substr((string) $sheet->title(), 0, 31));

                $styles = self::columnStyles($sheet->columnFormats());

                $writer->addRow(Row::fromValues(array_map(fn ($heading) => (string) $heading, $sheet->headings())));

                foreach ($sheet->generator() as $values) {
                    $writer->addRow(self::row(array_values($values), $styles));
                }
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * @param array<string,string> $formats letra de columna => formato
     * @return array<int,Style> posición de la columna (desde 0) => estilo
     */
    private static function columnStyles(array $formats): array
    {
        $styles = [];

        foreach ($formats as $letter => $format) {
            $styles[self::position($letter)] = (new Style())->withFormat($format === 'accounting' ? self::ACCOUNTING : $format);
        }

        return $styles;
    }

    /** A => 0, B => 1, ..., Z => 25, AA => 26 */
    private static function position(string $letter): int
    {
        $position = 0;

        foreach (str_split(strtoupper($letter)) as $char) {
            $position = $position * 26 + (ord($char) - 64);
        }

        return $position - 1;
    }

    private static function row(array $values, array $styles): Row
    {
        $cells = [];

        foreach ($values as $index => $value) {
            $style = $styles[$index] ?? null;

            // Los hipervínculos de las facturas vienen como fórmula =HYPERLINK("url","texto"); se muestra el texto
            if (is_string($value) && str_starts_with($value, '=HYPERLINK(')) {
                $cells[] = new FormulaCell($value, self::hyperlinkText($value), $style);

                continue;
            }

            $cells[] = Cell::fromValue(is_string($value) || is_int($value) || is_float($value) || is_bool($value) ? $value : null, $style);
        }

        return new Row($cells);
    }

    private static function hyperlinkText(string $formula): string
    {
        return preg_match('/^=HYPERLINK\(".*","(.*)"\)$/s', $formula, $found) ? $found[1] : '';
    }
}
