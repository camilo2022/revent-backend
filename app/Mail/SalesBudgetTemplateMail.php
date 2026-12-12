<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** Plantilla del presupuesto de ventas adjunta; sin archivo, avisa que no se pudieron traer las ventas de Siigo. */
class SalesBudgetTemplateMail extends Mailable
{
    use Queueable, SerializesModels;

    /** @param array{name:string,store:?string,content:string}|null $file */
    public function __construct(
        public string $month,
        public string $baseMonth,
        private ?array $file,
    ) {}

    public function build()
    {
        $mail = $this
            ->subject($this->file ? "Plantilla de presupuesto de ventas {$this->month}" : "No se pudo generar la plantilla de presupuesto {$this->month}")
            ->view('email.sales_budget_template', ['ready' => $this->file !== null, 'store' => $this->file['store'] ?? null]);

        return $this->file
            ? $mail->attachData($this->file['content'], $this->file['name'], ['mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
            : $mail;
    }
}
