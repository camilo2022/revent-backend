<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Reportes de la mañana: entran a la cola desde las 6:00 con un minuto de diferencia y salen en este orden, uno detrás de otro.
// Facturas va primero porque descarga las compras y los productos que después usan el 360 y compras.
Schedule::command('siigo:export-invoice-scheduled')->dailyAt('06:00');
Schedule::command('siigo:export-invoice-360-scheduled')->dailyAt('06:01');
Schedule::command('siigo:export-purchase-scheduled')->dailyAt('06:02');
Schedule::command('siigo:export-inventory-scheduled')->dailyAt('06:03');

// Fechas de ingreso por traslado del reporte de inventario: se actualizan antes de generarlo.
Schedule::command('siigo:warm-transfer-dates')->dailyAt('03:30');

// Cada hora de 8 a. m. a 11 p. m. El límite va a las 23:30 porque el cron arranca unos segundos después de la hora en punto:
// con 23:00 exactas la corrida de las 11 no saldría.
Schedule::command('siigo:sync-unico-scheduled')->hourly()->between('08:00', '23:30');

// Reporte del cumplimiento del día con la imagen del tablero: cada hora en punto de 8 a. m. a 10 p. m.
Schedule::command('siigo:sales-compliance-report')->hourlyAt(0)->between('08:00', '22:00')->withoutOverlapping();

// Ventas para el tablero de cumplimiento: cierra el día de ayer (lo vendido después de la última corrida de Único)
// y, el día 1, deja guardado el mes completo para el presupuesto del año siguiente.
Schedule::command('siigo:close-sales-day')->dailyAt('01:00');

Schedule::command('siigo:warm-purchase-cache')->dailyAt('00:00');

Schedule::command('siigo:cache-products-scheduled')->dailyAt('02:30');

// Copia de cuentas por pagar para cuando Siigo no responda. Va después del catálogo y las fotos, en su propia cola.
Schedule::command('siigo:sync-accounts-payable')->dailyAt('04:00');

// Traslados directos de ayer por bodega de tienda: un correo por bodega que los haya hecho.
Schedule::command('siigo:direct-transfer-alert')->dailyAt('06:00');

// Traslados por recepcionar: se mantiene al día para que el tablero abra al instante.
Schedule::command('siigo:sync-pending-transfers')->everyThirtyMinutes()->between('07:00', '22:00')->withoutOverlapping();
