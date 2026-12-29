<?php

namespace App\Jobs;

use App\Exports\InvoiceDetailSiigoExport;
use App\Exports\InvoiceSiigoMultiSheetExport;
use App\Jobs\Concerns\LoadsSiigoCatalogs;
use App\Jobs\Concerns\SendsExportMail;
use App\Mail\ExportInvoiceSiigoMail;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use App\Services\Siigo\SiigoSalesDocumentsService;
use App\Services\SiigoInventoryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Reporte de facturación de venta. El de facturación 360 es este mismo reporte con una hoja
 * adicional (la lógica 360 por factura): ver ExportInvoice360SiigoJob.
 *
 * Las facturas, notas crédito, compras y productos salen de lo guardado (SiigoInvoiceDocumentsCache) y solo se consulta
 * en Siigo lo que falte; con el filtro refresh se consulta todo de nuevo y se actualiza lo guardado.
 */
class ExportInvoiceSiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use SendsExportMail, LoadsSiigoCatalogs;

    public int $timeout = 7200;
    public int $tries = 1;

    public function __construct(public array $filters, public array|string $notifyEmail)
    {
        $this->onQueue('reports');
    }

    /** Si el exporte lleva la hoja 360 (resumen por factura con la lógica de las vendedoras). */
    protected function includes360(): bool
    {
        return false;
    }

    public function handle(): void
    {
        // Con tope: si algun dia el reporte crece de mas, falla solo este job y no el kernel matando a todo el worker
        ini_set('memory_limit', '1536M');

        $siigo = new SiigoInventoryService();
        $token = $siigo->auth();

        $sellers = $this->loadSellers($token, $this->filters);
        $costCenters = $this->loadCostCenters($token);
        $cache = app(SiigoInvoiceDocumentsCache::class);
        $refresh = !empty($this->filters['refresh']);
        $start = $this->filters['created_start'];
        $end = $this->filters['created_end'];

        $invoices = $cache->documents('invoices', $start, $end, $token, $refresh);
        $creditNotes = $cache->documents('credit_notes', $start, $end, $token, $refresh);

        // Los envíos programados traen siempre compras y productos al día
        $refreshCatalogs = $refresh || !empty($this->filters['refresh_catalogs']);
        $purchases = $cache->catalog('purchases', fn () => $siigo->getPurchases($token, $this->filters), $refreshCatalogs);
        $products = $cache->catalog('products', fn () => $siigo->getProducts($token, $this->filters), $refreshCatalogs);

        if ($this->includes360()) {
            $documents = app(SiigoSalesDocumentsService::class)->byCostCenter(
                $token,
                $costCenters,
                $this->filters['created_start'],
                $this->filters['created_end']
            );

            $export = new InvoiceSiigoMultiSheetExport(
                $sellers,
                $costCenters,
                $invoices,
                $creditNotes,
                $purchases,
                $products,
                $this->stores(),
                $documents
            );
        } else {
            $export = new InvoiceDetailSiigoExport(
                $sellers,
                $costCenters,
                $invoices,
                $creditNotes,
                $purchases,
                $products,
                $this->stores()
            );
        }

        $this->storeAndNotify($export, $this->exportFilename($this->includes360() ? 'facturas_de_venta_360' : 'facturas_de_venta'));
    }

    protected function mailClass(): string
    {
        return ExportInvoiceSiigoMail::class;
    }
}
