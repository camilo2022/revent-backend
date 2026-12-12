<?php

namespace App\Jobs;

use App\Services\Siigo\SiigoSalesCacheService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Cierra las ventas de un día y de los anteriores del mes que hayan quedado incompletos. Si era el último del mes,
 * deja el mes sincronizado: como los días ya están guardados, no hay que volver a consultarlos.
 */
class CloseSalesDaySiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;
    public int $timeout = 3600;
    /** Siigo a veces no responde de madrugada: se reintenta con espera larga. */
    public array $backoff = [900, 1800, 3600];

    public function __construct(private string $date)
    {
        $this->onQueue('reports');
    }

    public function handle(SiigoSalesCacheService $sales): void
    {
        $date = Carbon::parse($this->date);

        for ($day = $date->copy()->startOfMonth(); $day->lte($date); $day->addDay()) {
            $sales->day($day->toDateString());
        }

        $month = $date->format('Y-m');

        if ($date->isLastOfMonth() && !$sales->hasMonth($month)) {
            $sales->refreshMonth($month);
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error("[CloseSalesDaySiigoJob] Ventas del {$this->date}: " . $e->getMessage());
    }
}
