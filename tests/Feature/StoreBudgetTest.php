<?php

namespace Tests\Feature;

use App\Jobs\SendSalesBudgetTemplateSiigoJob;
use App\Models\Store;
use App\Models\StoreBudget;
use App\Models\User;
use App\Services\SalesBudget\SalesAccumulatedService;
use App\Services\SalesBudget\SalesBudgetDatabase;
use App\Services\SalesBudget\SalesBudgetStore;
use App\Services\SalesBudget\SalesComplianceService;
use App\Services\SalesBudget\SalesCutsService;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoSalesCacheService;
use App\Services\Siigo\SiigoSalesWarehousesService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use OwenIt\Auditing\Models\Audit;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Presupuesto de ventas de las tiendas (tabla store_budgets) y cumplimiento de ventas en la API.
 * Usa los usuarios sembrados `alegra` (tienda, bodega 3) y `operaciones`. Siigo siempre simulado y las ventas en memoria.
 */
class StoreBudgetTest extends TestCase
{
    use DatabaseTransactions;

    private const OWN = ['stores.budgets.all', 'stores.budgets.find'];

    private const MANAGEMENT = [...self::OWN, 'stores.budgets.view_all', 'stores.budgets.template', 'stores.budgets.store'];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'audit.console' => true,
            'cache.default' => 'array',
            'siigo.sales_compliance.sales_store' => 'array',
            'siigo.sales_compliance.budget_store' => 'array',
        ]);
        Storage::fake('local');
        $this->travelTo('2026-12-11 09:00:00');
        // Las pruebas no dependen de los presupuestos que haya en la base local (se deshace al terminar)
        StoreBudget::query()->delete();

        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'], ['id' => 24, 'name' => 'PORTAL'], ['id' => 31, 'name' => 'WEB'],
        ]));
    }

    private function acting(string $username, array $permissions): User
    {
        $user = User::where('username', $username)->firstOrFail();
        $user->syncRoles([]);
        $user->syncPermissions($permissions);
        Sanctum::actingAs($user = $user->fresh());
        Auth::guard('api')->setUser($user);

        return $user;
    }

    private function storeId(int $warehouse): int
    {
        return Store::where('siigo_warehouse_id', $warehouse)->value('id');
    }

    /** Ventas por fecha: [fecha => [[hora, total, bodega]]]. */
    private function siigo(array $days): void
    {
        $this->mock(SiigoClient::class, function ($mock) use ($days) {
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(fn ($endpoint, $query) => str_contains($endpoint, 'credit-notes') ? [] : collect($days[$query['created_start']] ?? [])
                ->map(fn ($d) => [
                    'total' => $d[1],
                    'cost_center' => $d[2],
                    'metadata' => ['created' => "{$query['created_start']}T{$d[0]}.1"],
                    'items' => [['warehouse' => ['id' => $d[2]], 'total' => $d[1]]],
                ])->all());
        });
    }

    private function syncJanuary(): void
    {
        $days = [];
        for ($d = 1; $d <= 31; $d++) {
            $days[sprintf('2026-01-%02d', $d)] = [['12:00:00', $d * 100, 3], ['12:00:00', 500, 24]];
        }
        $this->siigo($days);
        app(SiigoSalesCacheService::class)->refreshMonth('2026-01');
    }

    /** Plantilla descargada por la API y llena. */
    private function filled(int $warehouse, callable $fill): UploadedFile
    {
        $response = $this->get("/api/stores/budgets/template/{$this->storeId($warehouse)}?period=2027-01")->assertOk();
        $path = tempnam(sys_get_temp_dir(), 'bud') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $book = IOFactory::load($path);
        $fill($book->getSheetByName('presupuesto'), $book->getSheetByName('dias'));
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($path);

        return new UploadedFile($path, 'presupuesto.xlsx', null, null, true);
    }

    private function upload(int $warehouse, UploadedFile $file, bool $replace = false)
    {
        return $this->post("/api/stores/budgets/store/{$this->storeId($warehouse)}", ['file' => $file, 'replace' => $replace ? 1 : 0], ['Accept' => 'application/json']);
    }

    // ------------------------------------------------------------------ Acceso

    public function test_sin_sesion_401_y_sin_permiso_403(): void
    {
        $id = $this->storeId(3);
        $this->getJson("/api/stores/budgets/all/{$id}")->assertStatus(401);
        $this->getJson('/api/sales_compliance/all?date=2026-12-10')->assertStatus(401);
        $this->getJson('/api/sales_compliance/accumulated?date=2026-12-10')->assertStatus(401);
        $this->getJson('/api/sales_compliance/cuts?date=2026-12-10')->assertStatus(401);

        $this->acting('alegra', []);
        foreach (["stores/budgets/all/{$id}", 'stores/budgets/find/1', "stores/budgets/status/{$id}", "stores/budgets/template/{$id}", 'sales_compliance/all', 'sales_compliance/accumulated?date=2026-12-10', 'sales_compliance/cuts?date=2026-12-10'] as $url) {
            $this->getJson("/api/{$url}")->assertStatus(403);
        }
        $this->postJson("/api/stores/budgets/store/{$id}")->assertStatus(403);
        $this->postJson("/api/stores/budgets/sync/{$id}")->assertStatus(403);
    }

    public function test_cada_tienda_ve_solo_su_presupuesto(): void
    {
        $days = ['2027-01-01' => 25, '2027-01-02' => 75];
        $own = StoreBudget::create(['store_id' => $this->storeId(3), 'period' => '2027-01', 'value' => 1000, 'settings' => ['days' => $days]]);
        $other = StoreBudget::create(['store_id' => $this->storeId(24), 'period' => '2027-01', 'value' => 2000, 'settings' => ['days' => $days]]);

        $this->acting('alegra', self::OWN);
        $this->getJson("/api/stores/budgets/all/{$own->store_id}")->assertOk()->assertJsonCount(1, 'data.budgets')->assertJsonPath('data.budgets.0.value', 1000)->assertJsonPath('data.meta.pagination.total', 1);
        $this->getJson("/api/stores/budgets/find/{$own->id}")->assertOk()
            ->assertJsonPath('data.budget.days.0', ['date' => '2027-01-01', 'day' => 'viernes', 'percent' => 25, 'value' => 250])
            ->assertJsonPath('data.budget.days.1.value', 750);
        $this->getJson("/api/stores/budgets/all/{$other->store_id}")->assertStatus(422)->assertJsonPath('errors.store_id.0', 'No tienes acceso al presupuesto de esta tienda.');
        $this->getJson("/api/stores/budgets/find/{$other->id}")->assertStatus(404);

        $this->acting('alegra', self::MANAGEMENT);
        $this->getJson("/api/stores/budgets/all/{$other->store_id}")->assertOk()->assertJsonPath('data.budgets.0.value', 2000);
    }

    // ------------------------------------------------------------------ Carga

    public function test_descarga_la_plantilla_la_carga_y_guarda_los_porcentajes_en_settings(): void
    {
        $this->acting('alegra', self::MANAGEMENT);
        $this->syncJanuary();
        $file = $this->filled(3, function ($totals, $days) {
            $totals->setCellValue('D2', 30000001);
            $days->setCellValue('H2', 0.5);
        });

        $this->upload(3, $file)->assertStatus(201)->assertJsonPath('message', 'Presupuesto de 2027-01 guardado.')->assertJsonPath('data.budget.value', 30000001);

        $budget = StoreBudget::sole();
        $this->assertSame($this->storeId(3), $budget->store_id);
        $this->assertSame('2027-01', $budget->period);
        $this->assertCount(31, $budget->settings['days']);
        $this->assertEqualsWithDelta(50, $budget->settings['days']['2027-01-01'], 0.00001);
        $this->assertEqualsWithDelta(100, array_sum($budget->settings['days']), 0.0001);
        $this->assertSame(30000001, array_sum($budget->amounts()));
        $this->assertSame(1, Audit::where('auditable_type', StoreBudget::class)->where('auditable_id', $budget->id)->where('event', 'created')->count());
    }

    public function test_una_tienda_no_tiene_dos_presupuestos_del_mismo_mes(): void
    {
        $this->acting('alegra', self::MANAGEMENT);
        $this->syncJanuary();
        $fill = fn (int $value) => $this->filled(3, fn ($totals) => $totals->setCellValue('D2', $value));

        $this->upload(3, $fill(1000000))->assertStatus(201);
        // Sin confirmar no se toca el que ya existe
        $this->upload(3, $fill(2000000))->assertStatus(409)->assertJsonPath('error.value', 1000000)->assertJsonPath('error.new_value', 2000000);
        $this->assertSame(1000000, StoreBudget::sole()->value);

        $this->upload(3, $fill(2000000), true)->assertOk();
        $this->assertSame(2000000, StoreBudget::sole()->value);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        StoreBudget::create(['store_id' => $this->storeId(3), 'period' => '2027-01', 'value' => 1, 'settings' => ['days' => []]]);
    }

    public function test_rechaza_la_plantilla_de_otra_tienda_y_los_errores_del_excel(): void
    {
        $this->acting('alegra', self::MANAGEMENT);
        $this->syncJanuary();

        $this->upload(24, $this->filled(3, fn ($totals) => $totals->setCellValue('D2', 1000)))->assertStatus(422)->assertJsonPath('errors.file.0', fn ($message) => str_starts_with($message, 'El archivo no es de'));
        $this->upload(3, $this->filled(3, fn () => null))->assertStatus(422)->assertJsonPath('errors.file.0', fn ($message) => str_contains($message, 'falta el presupuesto total'));
        $this->assertSame(0, StoreBudget::count());
    }

    public function test_un_mes_sin_sincronizar_se_pide_por_correo(): void
    {
        Queue::fake();
        $this->acting('alegra', self::MANAGEMENT);
        $id = $this->storeId(3);

        $this->getJson("/api/stores/budgets/status/{$id}?period=2027-02")->assertOk()->assertJsonPath('data.status.synced', false)->assertJsonPath('data.status.base_period', '2026-02')->assertJsonPath('data.status.loaded', false);
        $this->getJson("/api/stores/budgets/template/{$id}?period=2027-02")->assertStatus(422);
        $this->postJson("/api/stores/budgets/sync/{$id}", ['period' => '2027-02', 'email' => 'x@gmail.com'])->assertStatus(422)->assertJsonValidationErrors('email');
        $this->postJson("/api/stores/budgets/sync/{$id}", ['period' => '2027-02', 'email' => 'alegra@revent.com.co'])->assertStatus(202)->assertJsonPath('data.status.job.state', 'en cola');
        Queue::assertPushedOn('reports', SendSalesBudgetTemplateSiigoJob::class);

        // 2026-12 todavía no termina
        $this->postJson("/api/stores/budgets/sync/{$id}", ['period' => '2027-12', 'email' => 'alegra@revent.com.co'])->assertStatus(422);
    }

    // ------------------------------------------------------------------ Cumplimiento

    public function test_el_cumplimiento_da_lo_mismo_que_la_web_y_muestra_todo_el_ranking(): void
    {
        $this->siigo(['2026-12-10' => [['11:00:00', 150, 3], ['13:00:00', 75, 3], ['15:00:00', 900, 24]]]);
        $day = ['2026-12-10' => 100];
        StoreBudget::create(['store_id' => $this->storeId(3), 'period' => '2026-12', 'value' => 1000, 'settings' => ['days' => $day]]);
        StoreBudget::create(['store_id' => $this->storeId(24), 'period' => '2026-12', 'value' => 2000, 'settings' => ['days' => $day]]);
        app(SalesBudgetStore::class)->save('2026-12', [
            3 => ['name' => 'ALEGRA', 'total' => 1000, 'days' => ['2026-12-10' => ['percent' => 1, 'amount' => 1000]]],
            24 => ['name' => 'PORTAL', 'total' => 2000, 'days' => ['2026-12-10' => ['percent' => 1, 'amount' => 2000]]],
        ]);
        $web = json_decode(json_encode(app(SalesComplianceService::class)->day('2026-12-10')), true);

        // La tienda Alegra ve el ranking completo: es la competencia entre todas
        $this->acting('alegra', ['sales_compliance.all']);
        $api = $this->getJson('/api/sales_compliance/all?date=2026-12-10')->assertOk()->json('data.compliance');

        $this->assertSame(['3 - ALEGRA', '24 - PORTAL'], array_column($api['stores'], 'name')); // orden fijo del reporte, no por porcentaje
        foreach (['stores', 'total', 'cuts', 'color_ranges', 'last_week'] as $key) {
            $this->assertEquals($web[$key], $api[$key], $key);
        }

        $this->getJson('/api/sales_compliance/all?date=2026-12-10&stores[]=3')->assertOk()->assertJsonCount(1, 'data.compliance.stores')->assertJsonPath('data.compliance.total.budget', 1000);
        $this->getJson('/api/sales_compliance/all?date=2026-12-12')->assertStatus(422)->assertJsonValidationErrors('date');

        // Se puede comparar contra otro día en vez del mismo día de la semana pasada
        $this->getJson('/api/sales_compliance/all?date=2026-12-10&compare=2026-12-09')->assertOk()->assertJsonPath('data.compliance.last_week.date', '2026-12-09');
        $this->getJson('/api/sales_compliance/all?date=2026-12-10&compare=2026-12-10')->assertStatus(422)->assertJsonValidationErrors('compare');
        $this->getJson('/api/sales_compliance/all?date=2026-12-10&compare=2026-12-12')->assertStatus(422)->assertJsonValidationErrors('compare');
    }

    public function test_el_acumulado_da_lo_mismo_que_el_servicio_con_el_presupuesto_de_la_api(): void
    {
        $this->siigo([
            '2026-12-01' => [['10:00:00', 400, 3], ['10:00:00', 600, 24]],
            '2026-12-10' => [['11:00:00', 150, 3], ['15:00:00', 900, 24]],
        ]);
        $days = ['2026-12-01' => 50, '2026-12-10' => 50];
        StoreBudget::create(['store_id' => $this->storeId(3), 'period' => '2026-12', 'value' => 1000, 'settings' => ['days' => $days]]);
        StoreBudget::create(['store_id' => $this->storeId(24), 'period' => '2026-12', 'value' => 2000, 'settings' => ['days' => $days]]);
        // El presupuesto de la web es otro: la API no debe usarlo
        app(SalesBudgetStore::class)->save('2026-12', [3 => ['name' => 'ALEGRA', 'total' => 99999, 'days' => ['2026-12-10' => ['percent' => 1, 'amount' => 99999]]]]);

        $budgets = app(SalesBudgetDatabase::class);
        $sales = app(SiigoSalesCacheService::class);
        $warehouses = app(SiigoSalesWarehousesService::class);
        $expected = json_decode(json_encode((new SalesAccumulatedService($sales, $warehouses, $budgets, new SalesComplianceService($sales, $warehouses, $budgets)))->month('2026-12-10')), true);

        $this->acting('alegra', ['sales_compliance.all']);
        $api = $this->getJson('/api/sales_compliance/accumulated?date=2026-12-10')->assertOk()->json('data.accumulated');

        foreach (['stores', 'total', 'base', 'has_budget'] as $key) {
            $this->assertEquals($expected[$key], $api[$key], $key);
        }
        $this->assertEquals(3000, $api['total']['budget_month']);
        $this->assertSame(config('siigo.sales_compliance.refresh_minutes'), $api['refresh_minutes']);
        $this->assertIsArray($api['base_months']);

        $this->getJson('/api/sales_compliance/accumulated?date=2026-12-10&stores[]=3')->assertOk()->assertJsonCount(1, 'data.accumulated.stores');
        $this->getJson('/api/sales_compliance/accumulated?date=2026-12-12')->assertStatus(422)->assertJsonValidationErrors('date');
        $this->getJson('/api/sales_compliance/accumulated?date=2026-12-10&base=2026-12')->assertStatus(422)->assertJsonValidationErrors('base');
        $this->getJson('/api/sales_compliance/accumulated?date=2026-12-10&base=2026-11')->assertOk()->assertJsonPath('data.accumulated.base.month', '2026-11');
    }

    public function test_los_cortes_360_dan_lo_mismo_que_la_web(): void
    {
        // Facturas de 1 par: el valor 360 depende del total (regla del reporte 360)
        $this->siigo([
            '2026-12-02' => [['10:00:00', 400000, 3], ['10:00:00', 600000, 24]],
            '2026-12-10' => [['11:00:00', 150000, 3], ['15:00:00', 900000, 24]],
        ]);
        $expected = json_decode(json_encode(app(SalesCutsService::class)->month('2026-12-10')), true);

        $this->acting('alegra', ['sales_compliance.all']);
        $api = $this->getJson('/api/sales_compliance/cuts?date=2026-12-10')->assertOk()->json('data.cuts');

        foreach (['cuts', 'stores', 'total', 'complete', 'rankings', 'is_current'] as $key) {
            $this->assertEquals($expected[$key], $api[$key], $key);
        }
        $this->assertSame(['cerrado', 'en curso'], array_slice(array_column($api['cuts'], 'state'), 0, 2));
        $this->assertSame(config('siigo.sales_compliance.refresh_minutes'), $api['refresh_minutes']);

        $this->getJson('/api/sales_compliance/cuts?date=2026-12-10&stores[]=3')->assertOk()->assertJsonCount(1, 'data.cuts.stores');
        $this->getJson('/api/sales_compliance/cuts?date=2026-12-12')->assertStatus(422)->assertJsonValidationErrors('date');
        $this->getJson('/api/sales_compliance/cuts?date=2026-12-10&stores[]=x')->assertStatus(422)->assertJsonValidationErrors('stores.0');
        // Un mes viejo sin sincronizar no se arma desde aquí (regla de negocio, 422)
        $this->getJson('/api/sales_compliance/cuts?date=2026-06-10')->assertStatus(422)->assertJsonPath('error.message', 'Ese mes no está sincronizado: no se pueden armar sus cortes desde aquí. Elige un mes más reciente.');
    }
}
