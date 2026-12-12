<?php

namespace App\Console\Commands;

use App\Jobs\SyncAccountsPayableSiigoJob;
use Illuminate\Console\Command;

class SyncAccountsPayableSiigoScheduled extends Command
{
    protected $signature = 'siigo:sync-accounts-payable';

    protected $description = 'Guarda la copia de cuentas por pagar que se muestra cuando Siigo no responde';

    public function handle(): int
    {
        SyncAccountsPayableSiigoJob::dispatch();

        $this->info('Copia de cuentas por pagar despachada.');

        return self::SUCCESS;
    }
}
