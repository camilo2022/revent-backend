<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class PendingTransfersAccessLinkMail extends Mailable
{
    use SerializesModels;

    public function __construct(
        public string $url
    ) {}

    public function build()
    {
        return $this
            ->subject('Acceso a Traslados por recepcionar REVENT CALZADO S.A.S.')
            ->view('email.access.pending_transfers');
    }
}
