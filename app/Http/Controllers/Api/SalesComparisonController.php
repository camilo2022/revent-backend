<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesComparison\SalesComparisonAllRequest;
use App\Http\Resources\SalesComparison\SalesComparisonResource;
use App\Services\SalesBudget\SalesComparisonService;
use App\Traits\ApiFailure;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;

/**
 * Comparativo de ventas por tienda: el mes al corte frente a otro mes (por defecto el anterior) y al mismo mes del año pasado.
 * Mismas ventas y mismos cálculos que la pantalla web.
 */
class SalesComparisonController extends Controller
{
    use ApiMessage, ApiResponser, ApiFailure;

    public function all(SalesComparisonAllRequest $request, SalesComparisonService $comparison)
    {
        // Los días de este mes que nadie ha consultado se traen de Siigo la primera vez
        set_time_limit(600);

        try {
            return $this->successResponse(
                new SalesComparisonResource($comparison->compare($request->input('month'), $request->input('base') ?: null, $request->input('cut') ?: null)),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
