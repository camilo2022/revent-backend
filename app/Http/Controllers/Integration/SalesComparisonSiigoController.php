<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\SalesComparison\DataRequest;
use App\Http\Requests\Integration\SalesComparison\SendAccessLinkRequest;
use App\Mail\SalesComparisonAccessLinkMail;
use App\Services\SalesBudget\SalesComparisonService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Comparativo de ventas por tienda: el mes al corte frente al mes anterior y al mismo mes del año pasado. Enlace firmado de 24 horas. */
class SalesComparisonSiigoController extends Controller
{
    use SendsAccessLink;

    public function __construct(private SalesComparisonService $comparison)
    {
    }

    public function sales_comparison_access()
    {
        return view('integration.sales_comparison.access');
    }

    public function sales_comparison_send_access_link(SendAccessLinkRequest $request)
    {
        return $this->sendAccessLink(
            $request,
            config('siigo.access.sales_comparison'),
            'siigo.sales_comparison',
            'el comparativo de ventas',
            fn (string $url) => new SalesComparisonAccessLinkMail($url)
        );
    }

    public function sales_comparison(Request $request)
    {
        // Los datos se piden aparte, con un enlace firmado que vence a la misma hora que el de la página
        $dataUrl = URL::temporarySignedRoute('siigo.sales_comparison_data', Carbon::createFromTimestamp((int) $request->query('expires')));

        return view('integration.sales_comparison.index', [
            'dataUrl' => $dataUrl,
            'today' => now()->toDateString(),
            'month' => now()->format('Y-m'),
        ]);
    }

    public function sales_comparison_data(DataRequest $request)
    {
        // Los días de este mes que nadie ha consultado se traen de Siigo la primera vez
        set_time_limit(600);

        try {
            return response()->json($this->comparison->compare(
                $request->validated('month'),
                $request->validated('base') ?: null,
                $request->validated('cut') ?: null
            ));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las ventas en Siigo. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }
}
