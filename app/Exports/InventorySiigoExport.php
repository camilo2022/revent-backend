<?php

namespace App\Exports;

use App\Exports\Contracts\StreamsXlsx;
use Generator;
use Illuminate\Contracts\Support\Responsable;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromGenerator;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

class InventorySiigoExport implements FromGenerator, Responsable, WithHeadings, WithTitle, StreamsXlsx
{
    use Exportable;

    /**
     * @param array $purchases fechas de compra: [código => [bodega => first_date, second_date]]
     * @param array $transfers fechas de ingreso por traslado: [bodega => [código => fechas]]
     * @param array $products productos de Siigo con sus bodegas (SiigoExportDataService)
     */
    public function __construct(
        protected string $name,
        protected array $purchases,
        protected array $stores,
        protected array $filters,
        protected array $transfers,
        protected array $products
    ) {
    }

    public function streamSheets(): array
    {
        return [$this];
    }

    public function columnFormats(): array
    {
        return [];
    }

    public function headings(): array
    {
        return [
            'CUENTA DE GRUPO',
            'CODIGO',
            'DESCRIPCION',
            'NOMBRE',
            'COLOR',
            'PROVEEDOR',
            'CATEGORIA',
            'TALLA',
            'CODIGO_BARRAS',
            'MARCA',
            'MODELO',
            'ESTADO',
            'BODEGA',
            'CANTIDAD',
            'FECHA',
            'SEGUNDA_FECHA',
            'DIFERENCIA',
        ];
    }

    public function title(): string
    {
        return $this->name;
    }

    public function generator(): Generator
    {
        foreach ($this->products as $product) {
            yield from $this->rows($product);
        }
    }

    /** Una fila por cada bodega donde el producto tiene saldo del signo pedido. */
    private function rows(array $product): Generator
    {
        $parts = preg_split(
            '/[*-]/',
            $product['name'] ?? ''
        );

        $count = count($parts);

        $name = $parts[0] ?? '';
        $color = $parts[1] ?? '';
        $provider = '';
        $category = '';
        $size = '';

        if ($count === 3) {
            $size = $parts[2] ?? '';
        } elseif ($count === 4) {
            $category = $parts[2] ?? '';
            $size = $parts[3] ?? '';
        } elseif ($count >= 5) {
            $provider = $parts[$count - 3] ?? '';
            $category = $parts[$count - 2] ?? '';
            $size = $parts[$count - 1] ?? '';
        }

        if (in_array($product['account_group']['id'] ?? null, config('siigo.inventory.excluded_account_groups'), true)) return;

        $operator = ($this->filters['positive'] ?? true) ? '>' : '<';
        foreach (collect($product['warehouses'] ?? [])->where('quantity', $operator, 0)->whereNotNull('id')->whereNotIn('id', config('siigo.inventory.excluded_warehouses')) as $warehouse) {
            // Las dos fechas de ingreso más antiguas entre las compras y las notas de traslado.
            $entryDates = array_values(array_unique(array_filter([
                $this->purchases[$product['code']][$warehouse['id']]['first_date'] ?? null,
                $this->purchases[$product['code']][$warehouse['id']]['second_date'] ?? null,
                ...($this->transfers[$warehouse['id']][$product['code']] ?? []),
            ])));
            sort($entryDates);

            $firstDate = $entryDates[0] ?? null;

            $secondDate = $entryDates[1] ?? null;

            $diffDays = ($firstDate && $secondDate) ? (new \DateTime($secondDate))->diff(new \DateTime($firstDate))->days : null;

            $warehouseId = $warehouse['id'] ?? null;
            $store = $this->stores[$warehouseId] ?? null;

            yield [
                'CUENTA DE GRUPO' => $product['account_group']['name'] ?? null,
                'CODIGO' => $product['code'] ?? null,
                'DESCRIPCION' => $product['name'] ?? null,
                'NOMBRE' => $name,
                'COLOR' => $color,
                'PROVEEDOR' => $provider,
                'CATEGORIA' => $category,
                'TALLA' => $size,
                'CODIGO_BARRAS' => $product['additional_fields']['barcode'] ?? null,
                'MARCA' => $product['additional_fields']['brand'] ?? null,
                'MODELO' => $product['additional_fields']['model'] ?? null,
                'ESTADO' => $store['status'] ?? 'APROBADO',
                'BODEGA' => ($store['code'] ?? 'S/C') . ' - ' . ($store['name'] ?? ($warehouse['name'] ?? null)),
                'CANTIDAD' => $warehouse['quantity'] ?? 0,
                'FECHA' => $firstDate,
                'SEGUNDA_FECHA' => $secondDate,
                'DIFERENCIA' => $diffDays,
            ];
        }
    }
}
