<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBudget\StoreBudgetAllRequest;
use App\Http\Requests\StoreBudget\StoreBudgetFindRequest;
use App\Http\Requests\StoreBudget\StoreBudgetStatusRequest;
use App\Http\Requests\StoreBudget\StoreBudgetStoreRequest;
use App\Http\Requests\StoreBudget\StoreBudgetSyncRequest;
use App\Http\Requests\StoreBudget\StoreBudgetTemplateRequest;
use App\Http\Resources\StoreBudget\StoreBudgetCollection;
use App\Http\Resources\StoreBudget\StoreBudgetResource;
use App\Http\Resources\StoreBudget\StoreBudgetStatusResource;
use App\Jobs\SendSalesBudgetTemplateSiigoJob;
use App\Models\StoreBudget;
use App\Services\SalesBudget\SalesBudgetDatabase;
use App\Services\SalesBudget\SalesBudgetTemplateService;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Traits\ApiFailure;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;
use Carbon\Carbon;

/**
 * Presupuesto de ventas de una tienda, uno por mes: se descarga la plantilla con las ventas del año anterior,
 * se llena y se carga. Usa la misma plantilla y las mismas ventas sincronizadas que el módulo web.
 */
class StoreBudgetController extends Controller
{
    use ApiMessage, ApiResponser, ApiFailure;

    public function all(StoreBudgetAllRequest $request, $store_id)
    {
        try {
            $budgets = StoreBudget::with('store')
                ->visibleTo($request->user())
                ->where('store_id', $store_id)
                ->when($request->filled('search'), function ($query) use ($request) {
                    return $query->where('period', 'LIKE', '%' . trim($request->input('search')) . '%');
                })
                ->orderBy($request->input('column') ?? 'period', $request->input('dir') ?? 'desc');

            $budgets = $budgets->paginate($request->integer('per_page', $budgets->count()));

            return $this->successResponse(
                new StoreBudgetCollection($budgets),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** El presupuesto del mes, día por día. */
    public function find(StoreBudgetFindRequest $request, $id)
    {
        try {
            $budget = StoreBudget::with('store')->visibleTo($request->user())->findOrFail($id);

            return $this->successResponse(
                new StoreBudgetResource($budget),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Si ya están sincronizadas las ventas del año anterior y si la tienda ya tiene presupuesto de ese mes. */
    public function status(StoreBudgetStatusRequest $request, SiigoSalesCacheService $sales, $store_id)
    {
        try {
            return $this->successResponse(
                new StoreBudgetStatusResource($this->periodStatus($sales, $store_id, $request->input('period'))),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    public function template(StoreBudgetTemplateRequest $request, SiigoSalesCacheService $sales, SalesBudgetTemplateService $template, $store_id)
    {
        try {
            $period = $request->input('period');
            $base = SalesBudgetTemplateService::baseMonth($period);

            if (!$sales->hasMonth($base)) {
                throw new \DomainException("Las ventas de {$base} no están sincronizadas. Pide la plantilla por correo.");
            }

            // Si la tienda ya tiene presupuesto en la API, la plantilla sale con él
            $file = $template->withBudgets(app(SalesBudgetDatabase::class))->file($period, $request->warehouse()) ?? throw new \DomainException('La bodega de la tienda no está habilitada para presupuesto.');

            return response()->streamDownload(fn () => print($file['content']), $file['name'], [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ]);
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** El mes no está sincronizado: un job trae las ventas del año anterior y envía la plantilla por correo. */
    public function sync(StoreBudgetSyncRequest $request, SiigoSalesCacheService $sales, $store_id)
    {
        try {
            $period = $request->input('period');
            $base = SalesBudgetTemplateService::baseMonth($period);

            if (Carbon::createFromFormat('!Y-m', $base)->endOfMonth()->isFuture()) {
                throw new \DomainException("El mes {$base} todavía no ha terminado: sus ventas no están completas.");
            }

            SendSalesBudgetTemplateSiigoJob::request($period, $request->warehouse(), $request->input('email'), true);

            return $this->successResponse(
                new StoreBudgetStatusResource($this->periodStatus($sales, $store_id, $period)),
                "Las ventas de {$base} se están sincronizando. La plantilla llegará a {$request->input('email')}.",
                202
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    /** Carga la plantilla llena. Si la tienda ya tiene presupuesto de ese mes responde 409, salvo que se confirme con replace. */
    public function store(StoreBudgetStoreRequest $request, $store_id)
    {
        try {
            $data = $request->budget();
            $budget = StoreBudget::firstOrNew(['store_id' => $store_id, 'period' => $data['period']]);

            if ($budget->exists && !$request->boolean('replace')) {
                return $this->errorResponse([
                    'message' => "La tienda ya tiene un presupuesto de {$data['period']}.",
                    'error' => 'Conflict',
                    'period' => $data['period'],
                    'value' => $budget->value,
                    'new_value' => $data['value'],
                ], 409);
            }

            $budget->fill($data)->save();

            return $this->successResponse(
                new StoreBudgetResource($budget->load('store')),
                "Presupuesto de {$budget->period} guardado.",
                $budget->wasRecentlyCreated ? 201 : 200
            );
        } catch (\Throwable $e) {
            return $this->failure($e);
        }
    }

    private function periodStatus(SiigoSalesCacheService $sales, $store_id, string $period): array
    {
        $base = SalesBudgetTemplateService::baseMonth($period);

        return [
            'period' => $period,
            'base_period' => $base,
            'synced' => $sales->hasMonth($base),
            'closed' => Carbon::createFromFormat('!Y-m', $base)->endOfMonth()->isPast(),
            'job' => SendSalesBudgetTemplateSiigoJob::status($base),
            'loaded' => StoreBudget::where('store_id', $store_id)->where('period', $period)->exists(),
        ];
    }
}
