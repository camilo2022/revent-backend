<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\SalesInventory\DataRequest;
use App\Http\Requests\Integration\SalesInventory\SendAccessLinkRequest;
use App\Mail\SalesInventoryAccessLinkMail;
use App\Services\SalesInventoryService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/** Ventas contra inventario: cuánto se debería tener de cada categoría y talla según lo que se vende. Enlace firmado de 24 horas. */
class SalesInventorySiigoController extends Controller
{
    use SendsAccessLink;

    public function __construct(private SalesInventoryService $inventory)
    {
    }

    public function sales_inventory_access()
    {
        return view('integration.sales_inventory.access');
    }

    public function sales_inventory_send_access_link(SendAccessLinkRequest $request)
    {
        return $this->sendAccessLink(
            $request,
            config('siigo.access.sales_inventory'),
            'siigo.sales_inventory',
            'ventas contra inventario',
            fn (string $url) => new SalesInventoryAccessLinkMail($url)
        );
    }

    public function sales_inventory(Request $request)
    {
        // Los datos se piden aparte, con un enlace firmado que vence a la misma hora que el de la página
        $dataUrl = URL::temporarySignedRoute('siigo.sales_inventory_data', Carbon::createFromTimestamp((int) $request->query('expires')));

        return view('integration.sales_inventory.index', [
            'dataUrl' => $dataUrl,
            'periods' => config('siigo.sales_inventory.periods'),
        ]);
    }

    public function sales_inventory_data(DataRequest $request)
    {
        // La primera vez se traen de Siigo las existencias y los días de venta que falten
        set_time_limit(600);

        try {
            return response()->json($this->inventory->board(
                $request->validated('store') ? (int) $request->validated('store') : null,
                (int) $request->validated('days'),
                $request->boolean('refresh')
            ));
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => 'No se pudieron consultar las ventas o el inventario en Siigo. Inténtalo de nuevo en unos minutos.'], 503);
        }
    }
}
