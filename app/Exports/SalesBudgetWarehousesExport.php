<?php

namespace App\Exports;

use App\Services\Siigo\SiigoSalesWarehousesService;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

/** Lista de tiendas que alimenta el desplegable de la hoja "presupuesto". */
class SalesBudgetWarehousesExport implements FromArray, WithHeadings, WithTitle, ShouldAutoSize
{
    public const TITLE = 'bodegas';

    public function __construct(private array $stores)
    {
    }

    public static function option(array $store): string
    {
        return SiigoSalesWarehousesService::label($store['id'], $store['name']);
    }

    public function headings(): array
    {
        return ['bodega', 'id', 'nombre'];
    }

    public function title(): string
    {
        return self::TITLE;
    }

    public function array(): array
    {
        return array_map(fn ($store) => [self::option($store), $store['id'], $store['name']], $this->stores);
    }
}
