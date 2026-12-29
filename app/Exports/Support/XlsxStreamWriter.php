<?php

namespace App\Exports\Support;

use App\Exports\Contracts\StreamsXlsx;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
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
        // Calibri 11, como el Excel anterior; los temporales de openspout van a storage, no a /tmp
        $writer = new Writer(new Options(FALLBACK_STYLE: self::style(), tempFolder: self::tempFolder()));
        $writer->openToFile($path);

        try {
            foreach (array_values($export->streamSheets()) as $position => $sheet) {
                if ($position > 0) {
                    $writer->addNewSheetAndMakeItCurrent();
                }

                $writer->getCurrentSheet()->setName(mb_substr((string) $sheet->title(), 0, 31));

                $styles = self::columnStyles($sheet->columnFormats());

                $writer->addRow(new Row(array_map(fn ($heading) => Cell::fromValue(self::normalize((string) $heading)), $sheet->headings())));

                foreach ($sheet->generator() as $values) {
                    $writer->addRow(self::row(array_values($values), $styles));
                }
            }
        } catch (\Throwable $e) {
            // Si falla a mitad no queda un archivo parcial, y un error al cerrar no tapa el original
            try {
                $writer->close();
            } catch (\Throwable) {
            }

            @unlink($path);

            throw $e;
        }

        $writer->close();
    }

    private static function style(?string $format = null): Style
    {
        return new Style(fontSize: 11, fontName: 'Calibri', format: $format);
    }

    private static function tempFolder(): string
    {
        $folder = storage_path('app/private/tmp/openspout');

        if (!is_dir($folder)) {
            @mkdir($folder, 0775, true);
        }

        return is_dir($folder) ? $folder : sys_get_temp_dir();
    }

    /** Como PhpSpreadsheet: un texto que es un número (tallas, códigos, '360') se escribe como número. */
    private static function normalize(mixed $value): mixed
    {
        return is_string($value) && DefaultValueBinder::dataTypeForValue($value) === DataType::TYPE_NUMERIC ? $value + 0 : $value;
    }

    /**
     * @param array<string,string> $formats letra de columna => formato
     * @return array<int,Style> posición de la columna (desde 0) => estilo
     */
    private static function columnStyles(array $formats): array
    {
        $styles = [];

        foreach ($formats as $letter => $format) {
            $styles[self::position($letter)] = self::style($format);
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

            // Los hipervínculos de las facturas vienen como fórmula =HYPERLINK("url","texto"); Excel la calcula al abrir
            if (is_string($value) && str_starts_with($value, '=HYPERLINK(')) {
                $cells[] = new FormulaCell($value, null, $style);

                continue;
            }

            $value = is_scalar($value) ? self::normalize($value) : ($value instanceof \Stringable ? (string) $value : null);
            $cells[] = Cell::fromValue($value, $style);
        }

        return new Row($cells);
    }

}
