<?php

namespace App\Console\Commands;

use App\Jobs\CloseSalesDaySiigoJob;
use Illuminate\Console\Command;

class CloseSalesDaySiigoScheduled extends Command
{
    protected $signature = 'siigo:close-sales-day';

    protected $description = 'Cierra las ventas de ayer para el tablero de cumplimiento y el acumulado del mes';

    public function handle(): int
    {
        CloseSalesDaySiigoJob::dispatch(now()->subDay()->toDateString());

        $this->info('Cierre de ventas de ayer despachado.');

        return self::SUCCESS;
    }
}
