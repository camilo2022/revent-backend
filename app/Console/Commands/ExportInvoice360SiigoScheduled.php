<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\DispatchesSiigoExport;
use App\Jobs\ExportInvoice360SiigoJob;

class ExportInvoice360SiigoScheduled extends DispatchesSiigoExport
{
    protected $signature = 'siigo:export-invoice-360-scheduled {--email=* : Enviar el reporte solo a este correo (se puede repetir)}';

    protected $description = 'Ejecuta la exportación automática de facturas 360 Siigo del mes en curso (cron)';

    protected string $successMessage = '✅ Job de exportación de facturas 360 Siigo despachado correctamente.';

    protected function job(): string
    {
        return ExportInvoice360SiigoJob::class;
    }

    /**
     * Compras y productos siempre al día. El día 1 (cierre del mes anterior) se vuelve a consultar todo el mes en Siigo;
     * los otros días, lo ya guardado se reutiliza y solo se consulta lo reciente.
     */
    protected function filters(): array
    {
        return parent::filters() + [
            'refresh' => now()->day === 1,
            'refresh_catalogs' => true,
        ];
    }
}
