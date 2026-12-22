<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\ExportsToEmail;
use App\Http\Requests\Integration\Export\InvoiceExportRequest;
use App\Jobs\ExportInvoiceSiigoJob;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use Illuminate\Http\Request;

class InvoiceSiigoController extends Controller
{
    use ExportsToEmail;

    public function export_invoice()
    {
        return view('integration.exports.invoice.form');
    }

    public function export_invoice_download(InvoiceExportRequest $request)
    {
        return $this->dispatchDateRangeExport($request, ExportInvoiceSiigoJob::class, 'integration.exports.invoice.result');
    }

    /** Qué tanto del periodo ya está guardado (lo usan los formularios de facturación y facturación 360). */
    public function export_invoice_cache_status(Request $request, SiigoInvoiceDocumentsCache $cache)
    {
        $validated = $request->validate([
            'month' => ['nullable', 'date_format:Y-m'],
            'created_start' => ['nullable', 'date', 'required_with:created_end'],
            'created_end' => ['nullable', 'date', 'required_with:created_start', 'after_or_equal:created_start'],
        ]);
        $filters = $this->dateRangeFilters($validated);

        try {
            return response()->json($cache->status($filters['created_start'], $filters['created_end']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }
}
