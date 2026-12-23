<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Reporte de cada hora del cumplimiento del día: resumen en el cuerpo y la imagen del tablero adjunta. */
class SalesComplianceReportMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public array $day,
        public string $image,
        public string $url
    ) {}

    public function build()
    {
        $clock = $this->day['clock'] ?? now()->format('H:i');
        $percent = $this->day['total']['percent'];

        return $this
            ->subject('Cumplimiento de ventas ' . now()->format('d/m') . ' a las ' . $clock . ($percent !== null ? ' · ' . rtrim(rtrim(number_format($percent, 1, ',', '.'), '0'), ',') . '%' : ''))
            ->view('email.sales_compliance_report')
            ->attachData($this->image, 'cumplimiento_ventas_' . $this->day['date'] . '_' . str_replace(':', '', $clock) . '.png', ['mime' => 'image/png']);
    }
}
