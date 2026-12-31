<?php

namespace App\Jobs;

use App\Exports\PurchaseSiigoExport;
use App\Jobs\Concerns\LoadsSiigoCatalogs;
use App\Jobs\Concerns\SendsExportMail;
use App\Mail\ExportPurchaseSiigoMail;
use App\Services\Siigo\SiigoExportDataService;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ExportPurchaseSiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    use SendsExportMail, LoadsSiigoCatalogs;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(public array $filters, public array|string $notifyEmail)
    {
        $this->onQueue('reports');
    }

    public function handle(): void
    {
        $data = app(SiigoExportDataService::class);
        $token = $this->siigoClient()->token();

        $costCenters = $this->loadCostCenters($token);
        $purchases = $data->purchases($token, $this->filters['created_start'] ?? null, $this->filters['created_end'] ?? null);

        // Sirve la descarga de productos de otro reporte de hace menos de una hora, si tiene todos los de estas compras
        $catalog = fn (int $minutes) => app(SiigoInvoiceDocumentsCache::class)->catalog('products', fn () => $data->productModels($token), $minutes);
        $products = $catalog(SiigoInvoiceDocumentsCache::SHARED_MINUTES);
        // Las compras también traen cuentas contables (fletes, energía...), que no están en productos
        $items = array_filter(array_merge(...array_map(fn ($purchase) => $purchase['items'] ?? [], $purchases)), fn ($item) => ($item['type'] ?? 'Product') === 'Product');
        $codes = array_filter(array_column($items, 'code'));

        if (array_diff_key(array_flip($codes), $products)) {
            $products = $catalog(0);
        }

        $this->storeAndNotify(new PurchaseSiigoExport($costCenters, $purchases, $products, $this->stores()), $this->exportFilename('compras'));
    }

    protected function mailClass(): string
    {
        return ExportPurchaseSiigoMail::class;
    }
}
