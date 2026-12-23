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
        // Un día pasado sale completo, con su cierre
        $clock = $this->day['clock'] ?? 'cierre';
        $percent = $this->day['total']['percent'];

        return $this
            ->subject('Cumplimiento de ventas ' . \Carbon\Carbon::parse($this->day['date'])->format('d/m') . ($this->day['clock'] ? ' a las ' . $clock : ' al cierre') . ($percent !== null ? ' · ' . rtrim(rtrim(number_format($percent, 1, ',', '.'), '0'), ',') . '%' : ''))
            ->view('email.sales_compliance_report')
            ->attachData($this->image, 'cumplimiento_ventas_' . $this->day['date'] . ($this->day['clock'] ? '_' . str_replace(':', '', $clock) : '_cierre') . '.png', ['mime' => 'image/png']);
    }
}
