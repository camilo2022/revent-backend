<?php

namespace App\Console\Commands;

use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Console\Command;

class CacheSalesSiigo extends Command
{
    protected $signature = 'siigo:cache-sales {month : Mes cerrado en formato AAAA-MM} {--force : Vuelve a consultarlo aunque ya esté guardado}';

    protected $description = 'Guarda en la caché de archivos las ventas de Siigo de un mes, para armar el presupuesto del año siguiente';

    public function handle(SiigoSalesCacheService $sales): int
    {
        $month = $this->argument('month');

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('El mes debe ir como AAAA-MM, por ejemplo 2026-01.');

            return self::FAILURE;
        }

        if ($sales->hasMonth($month) && !$this->option('force')) {
            $this->info("Las ventas de {$month} ya están guardadas (" . $sales->monthSavedAt($month) . ').');

            return self::SUCCESS;
        }

        ini_set('memory_limit', '-1');
        $startedAt = microtime(true);

        $days = $sales->refreshMonth($month, fn (int $day, int $total) => $this->line("Día {$day} de {$total}"), (bool) $this->option('force'));

        $this->info(sprintf(
            'Ventas de %s guardadas: %s movimientos, $%s en %d segundos.',
            $month,
            number_format(array_sum(array_map('count', $days)), 0, ',', '.'),
            number_format(array_sum(array_map(fn ($rows) => array_sum(array_column($rows, 2)), $days)), 0, ',', '.'),
            microtime(true) - $startedAt
        ));

        return self::SUCCESS;
    }
}
