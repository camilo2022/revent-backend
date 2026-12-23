<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\SalesCompliance\SalesComplianceAccumulatedRequest;
use App\Http\Requests\SalesCompliance\SalesComplianceAllRequest;
use App\Http\Requests\SalesCompliance\SalesComplianceCutsRequest;
use App\Http\Resources\SalesCompliance\SalesAccumulatedResource;
use App\Http\Resources\SalesCompliance\SalesComplianceResource;
use App\Http\Resources\SalesCompliance\SalesCutsResource;
use App\Services\SalesBudget\SalesAccumulatedService;
use App\Services\SalesBudget\SalesBudgetDatabase;
use App\Services\SalesBudget\SalesComplianceService;
use App\Services\SalesBudget\SalesCutsService;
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
                new SalesComplianceResource($compliance->day($request->input('date'), $request->warehouses(), $request->input('compare'))),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Cumplimiento acumulado del mes al día elegido, con la proyección del cierre según el mes comparado. */
    public function accumulated(SalesComplianceAccumulatedRequest $request, SiigoSalesCacheService $sales, SiigoSalesWarehousesService $warehouses, SalesBudgetDatabase $budgets)
    {
        // Un mes sin sincronizar recorre en Siigo los días que no estén en la caché
        set_time_limit(600);

        try {
            // Se arma a mano: desde el contenedor tomaría el presupuesto de la web y no el de store_budgets
            $accumulated = new SalesAccumulatedService($sales, $warehouses, $budgets, new SalesComplianceService($sales, $warehouses, $budgets));

            return $this->successResponse(
                new SalesAccumulatedResource($accumulated->month($request->input('date'), $request->warehouses(), $request->input('base'))),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Cortes 360 del mes: facturas 360 por tienda en cada corte semanal y el Top 10 de asesoras. */
    public function cuts(SalesComplianceCutsRequest $request, SalesCutsService $cuts)
    {
        // Un mes sin sincronizar recorre en Siigo los días que no estén en la caché
        set_time_limit(600);

        try {
            // No usa presupuesto: el servicio del contenedor sirve igual que en la web
            return $this->successResponse(
                new SalesCutsResource($cuts->month($request->input('date'), $request->warehouses())),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }
}
