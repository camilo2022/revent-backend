<?php

namespace App\Console\Commands;

use App\Services\Siigo\SiigoPendingTransfersService;
use Illuminate\Console\Command;

class SyncPendingTransfersSiigoScheduled extends Command
{
    protected $signature = 'siigo:sync-pending-transfers';

    protected $description = 'Actualiza los traslados por recepcionar (notas en tránsito con unidades pendientes)';

    public function handle(SiigoPendingTransfersService $transfers): int
    {
        $board = $transfers->sync();

        $this->info(count($board['transfers']) . ' notas por recepcionar, ' . array_sum(array_column($board['transfers'], 'pending')) . ' unidades.');

        return self::SUCCESS;
    }
}
