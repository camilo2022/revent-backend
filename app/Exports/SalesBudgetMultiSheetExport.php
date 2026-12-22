<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/** Plantilla del presupuesto de ventas: total por tienda, reparto por días, lista de bodegas y observaciones. */
class SalesBudgetMultiSheetExport implements WithMultipleSheets
{
    use Exportable;

    /** @param bool $loaded el mes ya tiene presupuesto cargado: la plantilla sale con él */
    public function __construct(private string $month, private string $baseMonth, private array $stores, private bool $loaded = false)
    {
    }

    public function sheets(): array
    {
        return [
            new SalesBudgetTotalsExport($this->month, $this->baseMonth, $this->stores),
            new SalesBudgetDaysExport($this->month, $this->baseMonth, $this->stores, $this->loaded),
            new SalesBudgetWarehousesExport($this->stores),
            new SalesBudgetNotesExport($this->month, $this->baseMonth, $this->loaded),
        ];
    }
}
