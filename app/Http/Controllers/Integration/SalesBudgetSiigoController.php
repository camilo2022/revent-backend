<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Integration\Concerns\SendsAccessLink;
use App\Http\Requests\Integration\SalesBudget\ConfirmRequest;
use App\Http\Requests\Integration\SalesBudget\MonthRequest;
use App\Http\Requests\Integration\SalesBudget\SendAccessLinkRequest;
use App\Http\Requests\Integration\SalesBudget\SyncRequest;
use App\Http\Requests\Integration\SalesBudget\TemplateRequest;
use App\Http\Requests\Integration\SalesBudget\UploadRequest;
use App\Jobs\SendSalesBudgetTemplateSiigoJob;
use App\Mail\SalesBudgetAccessLinkMail;
use App\Services\SalesBudget\SalesBudgetImportService;
use App\Services\SalesBudget\SalesBudgetStore;
use App\Services\SalesBudget\SalesBudgetTemplateService;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Presupuesto de ventas por tienda: se descarga la plantilla con las ventas del año anterior, se llena y se vuelve a subir.
 * Entra quien tenga el enlace firmado (24 horas); todas las acciones de la página van firmadas con el mismo vencimiento.
 */
class SalesBudgetSiigoController extends Controller
{
    use SendsAccessLink;

    private const PREVIEW_PREFIX = 'SIIGO:SALES-BUDGET-PREVIEW:';
    private const PREVIEW_MINUTES = 60;

    public function __construct(
        private SalesBudgetStore $budgets,
        private SiigoSalesCacheService $sales,
        private SiigoSalesWarehousesService $warehouses
    ) {
    }

    public function sales_budget_access()
    {
        return view('integration.sales_budget.access');
    }

    public function sales_budget_send_access_link(SendAccessLinkRequest $request)
    {
        return $this->sendAccessLink(
            $request,
            config('siigo.access.sales_budget'),
            'siigo.sales_budget',
            'presupuesto de ventas',
            fn (string $url) => new SalesBudgetAccessLinkMail($url)
        );
    }

    public function sales_budget(Request $request)
    {
        return $this->page($request);
    }

    /** Si ya están guardadas las ventas del año anterior y, si no, cómo va la consulta. */
    public function sales_budget_status(MonthRequest $request)
    {
        return response()->json($this->status(SalesBudgetTemplateService::baseMonth($request->validated('month'))));
    }

    private function status(string $base): array
    {
        return [
            'base_month' => $base,
            'ready' => $this->sales->hasMonth($base),
            'closed' => Carbon::createFromFormat('!Y-m', $base)->endOfMonth()->isPast(),
            'job' => SendSalesBudgetTemplateSiigoJob::status($base),
        ];
    }

    /** Los últimos 12 meses cerrados y los demás sincronizados: cuáles ya tienen sus ventas y cuáles no. */
    private function syncedMonths(): array
    {
        $synced = $this->sales->months();

        return collect(range(1, 12))
            ->map(fn ($ago) => now()->startOfMonth()->subMonths($ago)->format('Y-m'))
            ->merge(array_keys($synced))
            ->unique()
            ->sortDesc()
            ->map(fn ($month) => [
                'month' => $month,
                'budget_month' => Carbon::createFromFormat('!Y-m', $month)->addYear()->format('Y-m'),
                'synced' => $synced[$month] ?? null,
                'job' => SendSalesBudgetTemplateSiigoJob::status($month),
            ])
            ->values()
            ->all();
    }

    /** El mes no está sincronizado: un job trae las ventas del año anterior y envía la plantilla por correo. */
    public function sales_budget_sync(SyncRequest $request)
    {
        $month = $request->validated('month');
        $base = SalesBudgetTemplateService::baseMonth($month);

        if (Carbon::createFromFormat('!Y-m', $base)->endOfMonth()->isFuture()) {
            return response()->json(['message' => "El mes {$base} todavía no ha terminado."], 422);
        }

        $email = strtolower(trim($request->validated('email')));
        SendSalesBudgetTemplateSiigoJob::request($month, (int) $request->validated('warehouse') ?: null, $email);

        return response()->json(['requested' => "Listo. Cuando termine, la plantilla llega a {$email}."] + $this->status($base));
    }

    /** Plantilla de una tienda o, sin elegir ninguna, de todas. */
    public function sales_budget_template(TemplateRequest $request, SalesBudgetTemplateService $template)
    {
        $month = $request->validated('month');
        $base = SalesBudgetTemplateService::baseMonth($month);

        abort_unless($this->sales->hasMonth($base), 409, "Primero hay que sincronizar las ventas de {$base}.");

        $file = $template->file($month, (int) $request->validated('warehouse') ?: null);
        abort_unless((bool) $file, 404, 'La tienda no existe.');

        return response()->streamDownload(fn () => print($file['content']), $file['name'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /** Lee y revisa el archivo. Si está bien muestra el resumen; todavía no guarda el presupuesto. */
    public function sales_budget_preview(UploadRequest $request, SalesBudgetImportService $import)
    {
        $result = $import->read($request->file('file')->getRealPath());

        if ($result['errors']) {
            return $this->page($request, ['importErrors' => $result['errors']]);
        }

        $key = (string) Str::uuid();
        Cache::put(self::PREVIEW_PREFIX . $key, $result, now()->addMinutes(self::PREVIEW_MINUTES));

        return $this->page($request, [
            'preview' => $result + [
                'key' => $key,
                // Tiendas del archivo que ya tenían presupuesto y tiendas del mes que no se tocan
                'replaces' => array_intersect_key($saved = $this->budgets->get($result['month'])['stores'] ?? [], $result['stores']),
                'keeps' => count(array_diff_key($saved, $result['stores'])),
            ],
        ]);
    }

    public function sales_budget_confirm(ConfirmRequest $request)
    {
        $result = Cache::pull(self::PREVIEW_PREFIX . $request->validated('key'));

        if (!$result) {
            return $this->page($request, ['importErrors' => ['El resumen venció. Sube el archivo otra vez.']]);
        }

        $this->budgets->save($result['month'], $result['stores']);

        return redirect($this->signed($request, 'siigo.sales_budget'))
            ->with('status', "Presupuesto de {$result['month']} guardado para " . (count($result['stores']) === 1 ? SiigoSalesWarehousesService::label(key($result['stores']), current($result['stores'])['name']) : count($result['stores']) . ' tiendas') . '.');
    }

    private function page(Request $request, array $data = [])
    {
        // Si Siigo falla, la página abre igual y solo se puede descargar la plantilla completa
        $warehouses = rescue(fn () => $this->warehouses->all(), []);

        return view('integration.sales_budget.index', $data + [
            'warehouses' => $warehouses,
            'syncedMonths' => $this->syncedMonths(),
            'preview' => null,
            'importErrors' => [],
            'defaultMonth' => now()->startOfMonth()->addMonth()->format('Y-m'),
            'budgets' => collect($this->budgets->months())->map(fn ($month) => $this->budgets->get($month))->filter()->values(),
            'urls' => collect(['status', 'sync', 'template', 'preview', 'confirm'])
                ->mapWithKeys(fn ($action) => [$action => $this->signed($request, "siigo.sales_budget_{$action}")])
                ->all(),
        ]);
    }

    /** Enlace firmado que vence a la misma hora que el de la página actual. */
    private function signed(Request $request, string $route): string
    {
        return URL::temporarySignedRoute($route, Carbon::createFromTimestamp((int) $request->query('expires')));
    }
}
