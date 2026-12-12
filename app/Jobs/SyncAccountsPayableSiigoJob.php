<?php

namespace App\Jobs;

use App\Services\Siigo\AccountPayable\AccountPayableCopyService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Guarda la copia nocturna de cuentas por pagar, que las pantallas usan solo cuando Siigo no responde.
 * Solo consulta Siigo. Va en su propia cola (accounts-payable) para no atrasar ninguna otra.
 */
class SyncAccountsPayableSiigoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;
    public int $timeout = 3600;
    /** Siigo a veces no responde de madrugada: se reintenta con espera larga. */
    public array $backoff = [900, 1800, 3600];

    private string $startedAt;

    public function __construct()
    {
        $this->startedAt = now()->toDateTimeString();
        $this->onQueue(config('siigo.account_payable_copy.queue'));
    }

    public function handle(AccountPayableCopyService $copy): void
    {
        $result = $copy->sync(Carbon::parse($this->startedAt));

        // Los que faltaron se intentan otra vez; mientras tanto conservan su copia anterior
        if ($result['failed']) {
            throw new \RuntimeException(count($result['failed']) . " de {$result['providers']} proveedores sin actualizar: " . reset($result['failed']));
        }
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[SyncAccountsPayableSiigoJob] La copia de cuentas por pagar quedó sin actualizar (se conserva la anterior): ' . $e->getMessage());
    }
}
