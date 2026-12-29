<?php
namespace App\Exports;

use App\Exports\Contracts\StreamsXlsx;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class InvoiceSiigoMultiSheetExport implements WithMultipleSheets, StreamsXlsx
{
    use Exportable;

    protected $sheet_invoices;
    protected $sheet_invoices_details;

    public function __construct($sellers, $cost_centers, $invoices, $credit_notes, $purchases, $products, $stores, $documents)
    {
        $this->sheet_invoices = new InvoiceSiigoExport($sellers, $cost_centers, $invoices, $documents);
        $this->sheet_invoices_details = new InvoiceDetailSiigoExport($sellers, $cost_centers, $invoices, $credit_notes, $purchases, $products, $stores);
    }

    public function streamSheets(): array
    {
        return [$this->sheet_invoices, $this->sheet_invoices_details];
    }

    public function sheets(): array
    {
        return [
            $this->sheet_invoices,
            $this->sheet_invoices_details
        ];
    }
}
