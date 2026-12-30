<?php

namespace App\Jobs;

use App\Exports\PurchaseSiigoExport;
use App\Jobs\Concerns\LoadsSiigoCatalogs;
use App\Jobs\Concerns\SendsExportMail;
use App\Mail\ExportPurchaseSiigoMail;
use App\Services\Siigo\SiigoExportDataService;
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
        $products = array_column($data->products($token), 'additional_fields', 'code');

        $this->storeAndNotify(new PurchaseSiigoExport($costCenters, $purchases, $products, $this->stores()), $this->exportFilename('compras'));
    }

    protected function mailClass(): string
    {
        return ExportPurchaseSiigoMail::class;
    }
}
