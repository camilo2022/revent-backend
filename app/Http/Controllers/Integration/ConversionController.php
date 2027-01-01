<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\Conversion\DataRequest;
use App\Http\Requests\Integration\Conversion\SendAccessLinkRequest;
use App\Mail\ConversionAccessLinkMail;
use App\Services\AlterVision\AlterVisionAccessException;
use App\Services\ConversionService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Conversión por hora y tienda (facturas de Siigo ÷ grupos que entran según AlterVision). Enlace firmado de 24 horas. */
class ConversionController extends Controller
{
    use SendsAccessLink;

    public function __construct(private ConversionService $conversion)
    {
    }

    public function conversion_access()
    {
        return view('integration.conversion.access');
    }

    public function conversion_send_access_link(SendAccessLinkRequest $request)
    {
        return $this->sendAccessLink($request, config('siigo.access.conversion'), 'siigo.conversion', 'conversión por hora', fn (string $url) => new ConversionAccessLinkMail($url));
    }

    public function conversion(Request $request)
    {
        return view('integration.conversion.index', [
            'dataUrl' => URL::temporarySignedRoute('siigo.conversion_data', Carbon::createFromTimestamp((int) $request->query('expires'))),
        ]);
    }

    public function conversion_data(DataRequest $request)
    {
        set_time_limit(300);

        try {
            return response()->json($this->conversion->board($request->validated('date')));
        } catch (AlterVisionAccessException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las visitas o las ventas. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }
}
