<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SalesInventoryAccessLinkMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public string $url
    ) {}

    public function build()
    {
        return $this
            ->subject('Acceso a Ventas contra inventario REVENT CALZADO S.A.S.')
            ->view('email.access.sales_inventory');
    }
}
