<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\SalesCompliance\AccumulatedRequest;
use App\Http\Requests\Integration\SalesCompliance\CutsRequest;
use App\Http\Requests\Integration\SalesCompliance\DataRequest;
use App\Http\Requests\Integration\SalesCompliance\SendAccessLinkRequest;
use App\Mail\SalesComplianceAccessLinkMail;
use App\Services\AlterVision\AlterVisionAccessException;
use App\Services\ConversionService;
use App\Services\SalesBudget\SalesAccumulatedService;
use App\Services\SalesBudget\SalesComplianceService;
use App\Services\SalesBudget\SalesCutsService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Tablero de cumplimiento del presupuesto de ventas por tienda. Entra quien tenga el enlace firmado (24 horas). */
class SalesComplianceSiigoController extends Controller
{
    use SendsAccessLink;

    public function __construct(private SalesComplianceService $compliance)
    {
    }

    public function sales_compliance_access()
    {
        return view('integration.sales_compliance.access');
    }

    public function sales_compliance_send_access_link(SendAccessLinkRequest $request)
    {
        // Cualquier correo de la empresa puede ver el tablero: el enlace solo le llega a quien de verdad tiene ese buzón
        $email = strtolower(trim($request->validated('email')));
        $allowed = str_ends_with($email, '@' . config('siigo.mail.domain')) ? [$email] : [];

        return $this->sendAccessLink(
            $request,
            $allowed,
            'siigo.sales_compliance',
            'cumplimiento de ventas',
            fn (string $url) => new SalesComplianceAccessLinkMail($url)
        );
    }

    public function sales_compliance(Request $request)
    {
        // Los datos se piden aparte, con un enlace firmado que vence a la misma hora que el de la página
        $expires = Carbon::createFromTimestamp((int) $request->query('expires'));

        return view('integration.sales_compliance.index', [
            'dataUrl' => URL::temporarySignedRoute('siigo.sales_compliance_data', $expires),
            'accumulatedUrl' => URL::temporarySignedRoute('siigo.sales_compliance_accumulated', $expires),
            'cutsUrl' => URL::temporarySignedRoute('siigo.sales_compliance_cuts', $expires),
            // Solo si hay usuario de AlterVision: sin él, el tablero queda igual que siempre
            'visitorsUrl' => ConversionService::isConfigured() ? URL::temporarySignedRoute('siigo.sales_compliance_visitors', $expires) : '',
            // Meses con que se puede proyectar el acumulado: los sincronizados
            'baseMonths' => array_reverse(array_keys(collect(app(\App\Services\Siigo\SiigoSalesCacheService::class)->months())->sortKeys()->all())),
            'today' => now()->toDateString(),
            'refreshMinutes' => config('siigo.sales_compliance.refresh_minutes'),
        ]);
    }

    public function sales_compliance_data(DataRequest $request)
    {
        // La primera consulta de un día recorre todas sus facturas en Siigo
        set_time_limit(600);

        try {
            $stores = array_map('intval', array_filter(explode(',', (string) $request->validated('stores'))));

            return response()->json($this->compliance->day($request->validated('date'), $stores, $request->validated('compare')));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las ventas en Siigo. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }

    /** Personas y grupos que entraron a cada tienda en el día (AlterVision). Va aparte: si falla, el cumplimiento se ve igual. */
    public function sales_compliance_visitors(DataRequest $request, ConversionService $conversion)
    {
        try {
            return response()->json([
                'date' => $request->validated('date'),
                'stores' => (object) $conversion->entriesByStore($request->validated('date')),
            ]);
        } catch (AlterVisionAccessException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las visitas en AlterVision.'], 503);
        }
    }

    /** Cumplimiento acumulado del mes al día elegido, con la proyección del cierre según el mes comparado. */
    public function sales_compliance_accumulated(AccumulatedRequest $request, SalesAccumulatedService $accumulated)
    {
        // Un mes sin sincronizar recorre en Siigo los días que no estén en la caché
        set_time_limit(600);

        try {
            $stores = array_map('intval', array_filter(explode(',', (string) $request->validated('stores'))));

            return response()->json($accumulated->month($request->validated('date'), $stores, $request->validated('base')));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las ventas en Siigo. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }

    /** Cortes 360 del mes: facturas 360 por tienda en cada corte semanal. */
    public function sales_compliance_cuts(CutsRequest $request, SalesCutsService $cuts)
    {
        // Un mes sin sincronizar recorre en Siigo los días que no estén en la caché
        set_time_limit(600);

        try {
            $stores = array_map('intval', array_filter(explode(',', (string) $request->validated('stores'))));

            return response()->json($cuts->month($request->validated('date'), $stores));
        } catch (\DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las ventas en Siigo. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }
}
