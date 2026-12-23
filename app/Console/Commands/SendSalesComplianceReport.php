<?php

namespace App\Console\Commands;

use App\Mail\SalesComplianceReportMail;
use App\Services\SalesBudget\SalesComplianceImageService;
use App\Services\SalesBudget\SalesComplianceService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/** Envía por correo el cumplimiento del día con la imagen del tablero (cada hora en punto de 8 a. m. a 10 p. m.). */
class SendSalesComplianceReport extends Command
{
    protected $signature = 'siigo:sales-compliance-report {--email=* : Enviar solo a este correo (se puede repetir)}';

    protected $description = 'Envía por correo el cumplimiento de ventas del día con la imagen del tablero';

    public function handle(SalesComplianceService $compliance, SalesComplianceImageService $image): int
    {
        // La primera consulta de la hora trae de Siigo lo vendido hasta ahora
        set_time_limit(600);
        $day = $compliance->day(now()->toDateString());
        $emails = $this->option('email') ?: config('siigo.sales_compliance.report_emails');
        // Enlace firmado al tablero en vivo, que vence a medianoche como los que se piden por correo
        $url = URL::temporarySignedRoute('siigo.sales_compliance', now()->endOfDay());

        Mail::to($emails)->send(new SalesComplianceReportMail($day, $image->png($day), $url));
        $this->info('Reporte de cumplimiento enviado a ' . implode(', ', (array) $emails) . '.');

        return self::SUCCESS;
    }
}
