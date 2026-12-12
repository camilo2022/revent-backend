<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesCompliance\SalesComplianceAllRequest;
use App\Http\Resources\SalesCompliance\SalesComplianceResource;
use App\Services\SalesBudget\SalesBudgetDatabase;
use App\Services\SalesBudget\SalesComplianceService;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use App\Traits\ApiFailure;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;

/**
 * Cumplimiento del presupuesto de ventas por tienda en un día. Mismos cálculos y mismas ventas que el tablero web;
 * el presupuesto sale de la tabla store_budgets. Es el ranking de todas las tiendas para quien tenga el permiso.
 */
class SalesComplianceController extends Controller
{
    use ApiMessage, ApiResponser, ApiFailure;

    public function all(SalesComplianceAllRequest $request, SiigoSalesCacheService $sales, SiigoSalesWarehousesService $warehouses, SalesBudgetDatabase $budgets)
    {
        // La primera consulta de un día recorre todas sus facturas en Siigo
        set_time_limit(600);

        try {
            $compliance = new SalesComplianceService($sales, $warehouses, $budgets);

            return $this->successResponse(
                new SalesComplianceResource($compliance->day($request->input('date'), $request->warehouses())),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
