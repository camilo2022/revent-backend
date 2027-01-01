<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\PendingTransfers\SendAccessLinkRequest;
use App\Mail\PendingTransfersAccessLinkMail;
use App\Services\Siigo\SiigoPendingTransfersService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Traslados por recepcionar: notas enviadas a una bodega de tránsito que siguen sin recibir. Enlace firmado de 24 horas. */
class PendingTransfersSiigoController extends Controller
{
    use SendsAccessLink;

    public function __construct(private SiigoPendingTransfersService $transfers)
    {
    }

    public function pending_transfers_access()
    {
        return view('integration.pending_transfers.access');
    }

    public function pending_transfers_send_access_link(SendAccessLinkRequest $request)
    {
        return $this->sendAccessLink(
            $request,
            config('siigo.access.pending_transfers'),
            'siigo.pending_transfers',
            'traslados por recepcionar',
            fn (string $url) => new PendingTransfersAccessLinkMail($url)
        );
    }

    public function pending_transfers(Request $request)
    {
        // Los datos se piden aparte, con un enlace firmado que vence a la misma hora que el de la página
        return view('integration.pending_transfers.index', [
            'dataUrl' => URL::temporarySignedRoute('siigo.pending_transfers_data', Carbon::createFromTimestamp((int) $request->query('expires'))),
            'lateDays' => config('siigo.pending_transfers.late_days'),
        ]);
    }

    /** Entrega lo guardado al instante; con refresh=1 (o si no hay nada guardado) vuelve a consultar Siigo. */
    public function pending_transfers_data(Request $request)
    {
        set_time_limit(600);

        try {
            return response()->json($this->transfers->board($request->boolean('refresh')));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'Siigo no entregó todos los traslados. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }
}
