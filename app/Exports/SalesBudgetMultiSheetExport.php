<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Plantilla del presupuesto de ventas: total por tienda, reparto por días y lista de bodegas. */
class SalesBudgetMultiSheetExport implements WithMultipleSheets
{
    use Exportable;

    public function __construct(private string $month, private string $baseMonth, private array $stores)
    {
    }

    public function sheets(): array
    {
        return [
            new SalesBudgetTotalsExport($this->month, $this->baseMonth, $this->stores),
            new SalesBudgetDaysExport($this->month, $this->baseMonth, $this->stores),
            new SalesBudgetWarehousesExport($this->stores),
        ];
    }
}
