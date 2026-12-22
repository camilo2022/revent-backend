<?php

namespace App\Console\Commands;

use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CacheInvoicesSiigo extends Command
{
    protected $signature = 'siigo:cache-invoices {month : Mes en formato AAAA-MM} {--force : Vuelve a consultar los días aunque ya estén guardados}';

    protected $description = 'Guarda las facturas y notas crédito de Siigo de un mes, para que el reporte de facturación (y el 360) salga sin consultarlas';

    public function handle(SiigoInvoiceDocumentsCache $cache, SiigoClient $client): int
    {
        $month = $this->argument('month');

        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            $this->error('El mes debe ir como AAAA-MM, por ejemplo 2026-01.');

            return self::FAILURE;
        }

        $start = Carbon::createFromFormat('!Y-m', $month);

        if ($start->isFuture()) {
            $this->error("El mes {$month} todavía no empieza.");

            return self::FAILURE;
        }

        $startedAt = microtime(true);
        $from = $start->copy()->startOfMonth()->format('Y-m-d H:i:s');
        $to = $start->copy()->endOfMonth()->endOfDay()->format('Y-m-d H:i:s');
        $counts = [];
        $total = 0;

        // Día por día y con token nuevo cada día: un mes grande tarda más de lo que dura un token
        for ($day = $start->copy(); $day->isSameMonth($start) && !$day->isFuture(); $day->addDay()) {
            $token = $client->token(true);

            foreach (SiigoInvoiceDocumentsCache::TYPES as $type) {
                $total += count($cache->documents($type, $day->copy()->startOfDay()->format('Y-m-d H:i:s'), $day->copy()->endOfDay()->format('Y-m-d H:i:s'), $token, (bool) $this->option('force'), $counts));
            }

            $this->output->write("\rDía {$day->day} de {$start->daysInMonth}");
        }

        $this->newLine();

        $status = $cache->status($from, $to);
        $this->info(sprintf(
            'Facturas y notas crédito de %s: %s documentos; %d de %d días guardados (%d días consultados en Siigo) en %d segundos.',
            $month,
            number_format($total, 0, ',', '.'),
            $status['cached'],
            $status['days'],
            $counts['from_siigo'] ?? 0,
            round(microtime(true) - $startedAt)
        ));

        return self::SUCCESS;
    }
}
