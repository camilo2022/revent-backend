<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\Cell\StringValueBinder;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Excel del reporte: una columna por campo elegido y la fila de títulos resaltada. */
// Todo se escribe como texto: lo que escriben las personas (observaciones, respuestas) no se vuelve fórmula
class ReportExport extends StringValueBinder implements FromArray, ShouldAutoSize, WithCustomValueBinder, WithHeadings, WithStyles
{
    /**
     * @param array<int, array{data_key: string, label: string}> $columns
     * @param array<int, array<string, mixed>> $rows
     */
    public function __construct(private array $columns, private array $rows)
    {
    }

    public function headings(): array
    {
        return array_column($this->columns, 'label');
    }

    public function array(): array
    {
        return array_map(
            fn ($row) => array_map(fn ($column) => $this->cell($row[$column['data_key']] ?? ''), $this->columns),
            $this->rows
        );
    }

    /** Los archivos (lista de { name, url }) van como sus enlaces, uno por línea. */
    private function cell($value)
    {
        return is_array($value) ? implode("\n", array_map(fn ($file) => $file['url'] ?? '', $value)) : $value;
    }

    public function styles(Worksheet $sheet): array
    {
        return [1 => ['font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']], 'fill' => ['fillType' => 'solid', 'startColor' => ['rgb' => '321FDB']]]];
    }
}
