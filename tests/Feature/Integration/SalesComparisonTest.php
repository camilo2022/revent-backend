<?php

namespace Tests\Feature\Integration;

use App\Mail\SalesComparisonAccessLinkMail;
use App\Models\User;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Comparativo de ventas (web y API). Siigo siempre simulado y las cachés en memoria. */
class SalesComparisonTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'siigo.sales_compliance.sales_store' => 'array',
            'siigo.sales_compliance.budget_store' => 'array',
        ]);
        Storage::fake('local');
        $this->travelTo('2026-12-14 15:00:00');

        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'], ['id' => 24, 'name' => 'PORTAL'], ['id' => 31, 'name' => 'WEB'],
        ]));

        // [fecha => [[hora, total, bodega]]]
        $this->siigo([
            '2026-12-02' => [['10:00:00', 300, 3], ['11:00:00', 1000, 31]],
            '2026-12-03' => [['12:00:00', 150, 24]],
            '2026-12-14' => [['09:00:00', 100, 3]],
            '2026-11-02' => [['10:00:00', 200, 3]],
            '2026-11-03' => [['10:00:00', 100, 24]],
            '2026-11-14' => [['10:00:00', 50, 3], ['18:00:00', 999, 3]], // la de las 6 p. m. es después de la hora de hoy
            '2026-11-20' => [['10:00:00', 500, 3]], // después del día de corte
            '2025-12-05' => [['10:00:00', 400, 3]],
        ]);
        $sales = app(SiigoSalesCacheService::class);
        $sales->refreshMonth('2026-11');
        $sales->refreshMonth('2025-12');
    }

    private function siigo(array $days): void
    {
        $this->mock(SiigoClient::class, function ($mock) use ($days) {
            $mock->shouldReceive('token')->andReturn('token');
            // [hora, total, bodega, centro de costo (por defecto el de la tienda de la bodega), 'nc' si es nota crédito, fecha del documento]
            $mock->shouldReceive('paginate')->andReturnUsing(fn ($endpoint, $query) => collect($days[$query['created_start']] ?? [])
                ->filter(fn ($d) => str_contains($endpoint, 'credit') === (($d[4] ?? null) === 'nc'))
                ->map(fn ($d) => [
                    'total' => $d[1],
                    'cost_center' => $d[3] ?? 1000 + $d[2],
                    'date' => $d[5] ?? $query['created_start'],
                    'metadata' => ['created' => "{$query['created_start']}T{$d[0]}.12"],
                    'items' => [['warehouse' => ['id' => $d[2]], 'total' => $d[1]]],
                ])->values()->all());
        });
    }

    private function data(string $query): array
    {
        return $this->getJson(URL::temporarySignedRoute('siigo.sales_comparison_data', now()->addDay()) . '&' . $query)->assertOk()->json();
    }

    public function test_compara_al_mismo_dia_y_a_la_misma_hora_contra_el_mes_anterior_y_el_ano_anterior(): void
    {
        $data = $this->data('month=2026-12&base=2026-11&cut=2026-12-14');
        $stores = collect($data['stores'])->keyBy('id');

        $this->assertSame('15:00', $data['clock']);
        // Alegra: noviembre hasta el 14 a las 3 p. m. = 200 + 50; diciembre de 2025 hasta el 14 = 400
        $this->assertEquals(['sales' => 400, 'previous' => 250, 'last_year' => 400, 'difference_month' => 150, 'growth_month' => 60, 'times_month' => 1.6, 'difference_year' => 0, 'growth_year' => 0, 'times_year' => 1],
            array_intersect_key($stores[3], array_flip(['sales', 'previous', 'last_year', 'difference_month', 'growth_month', 'times_month', 'difference_year', 'growth_year', 'times_year'])));
        // Portal no vendió el año anterior: no hay porcentaje contra el año
        $this->assertSame([150, 100, 0, 50, null], [$stores[24]['sales'], $stores[24]['previous'], $stores[24]['last_year'], (int) $stores[24]['growth_month'], $stores[24]['growth_year']]);
        // La bodega WEB no es tienda: no está ni suma
        $this->assertArrayNotHasKey(31, $stores->all());
        $this->assertSame([550, 350, 400], [$data['total']['sales'], $data['total']['previous'], $data['total']['last_year']]);
        $this->assertSame(550, (int) array_sum($data['periods']['current']['daily']));
    }

    public function test_cuenta_por_centro_de_costo_como_siigo_y_deja_fuera_administracion(): void
    {
        $this->siigo([
            '2026-12-02' => [['10:00:00', 300, 3], ['11:00:00', 1000, 31]],
            '2026-12-03' => [['12:00:00', 150, 24]],
            '2026-12-14' => [['09:00:00', 100, 3]],
            // Administración factura sacando de la bodega de Alegra: no es venta de ninguna tienda
            '2026-12-10' => [['10:00:00', 5000, 3, 189], ['11:00:00', 2000, 3, 189, 'nc'], ['12:00:00', 40, 3, 1024, 'nc']],
        ]);

        $stores = collect($this->data('month=2026-12&cut=2026-12-14')['stores'])->keyBy('id');

        // La devolución de un par de Alegra que recibió Portal se le resta a Portal, igual que en Siigo
        $this->assertSame([400, 110], [(int) $stores[3]['sales'], (int) $stores[24]['sales']]);
    }

    public function test_sin_mes_comparado_solo_trae_el_ano_anterior_y_avisa_si_un_mes_no_esta_sincronizado(): void
    {
        $data = $this->data('month=2026-12');
        $this->assertNull($data['periods']['previous']);
        $this->assertNull($data['total']['growth_month']);
        $this->assertSame(400, $data['total']['last_year']);

        $data = $this->data('month=2026-12&base=2026-06');
        $this->assertFalse($data['periods']['previous']['available']);
        $this->assertSame('not_synced', $data['periods']['previous']['reason']);
        $this->assertNull($data['total']['previous']);

        // Un mes pasado va completo si no se elige corte
        $this->assertSame(30, $this->data('month=2026-11&base=2026-10')['cut_day']);
    }

    public function test_valida_el_mes_y_el_corte(): void
    {
        $url = URL::temporarySignedRoute('siigo.sales_comparison_data', now()->addDay());
        $this->getJson("{$url}&month=2027-01")->assertStatus(422);
        $this->getJson("{$url}&month=2026-12&base=2026-12")->assertStatus(422);
        $this->getJson("{$url}&month=2026-12&cut=2026-11-30")->assertStatus(422);
        $this->getJson("{$url}&month=2026-12&cut=2026-12-15")->assertStatus(422);
    }

    public function test_solo_se_entra_con_el_enlace_firmado_y_el_enlace_es_solo_para_los_correos_autorizados(): void
    {
        $this->get(route('siigo.sales_comparison'))->assertForbidden();
        $this->get(route('siigo.sales_comparison_data'))->assertForbidden();
        $this->get(URL::temporarySignedRoute('siigo.sales_comparison', now()->addDay()))->assertOk()->assertSee('Comparativo de ventas');

        Mail::fake();
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        foreach (['alguien@gmail.com', 'alegra@revent.com.co', 'contabilidad@revent.com.co'] as $email) {
            $this->post(route('siigo.sales_comparison_send_access_link'), ['email' => $email])->assertSessionHasErrors('email');
        }
        Mail::assertNothingSent();
        $this->app['session']->flush();
        foreach (['Tecnologia@revent.com.co', 'ingenieria@revent.com.co', 'leanmanagement@revent.com.co', 'operaciones@revent.com.co'] as $email) {
            $this->post(route('siigo.sales_comparison_send_access_link'), ['email' => $email])->assertSessionHas('status');
        }
        Mail::assertSent(SalesComparisonAccessLinkMail::class, 4);
    }

    public function test_la_api_pide_sesion_y_permiso_y_devuelve_lo_mismo_que_la_web(): void
    {
        $this->getJson('/api/sales_comparison/all?month=2026-12')->assertStatus(401);

        $user = User::where('username', 'alegra')->firstOrFail();
        $user->syncRoles([]);
        $user->syncPermissions([]);
        Sanctum::actingAs($user = $user->fresh());
        Auth::guard('api')->setUser($user);
        $this->getJson('/api/sales_comparison/all?month=2026-12')->assertStatus(403);

        $user->givePermissionTo('sales_comparison.all');
        Sanctum::actingAs($user = $user->fresh());
        Auth::guard('api')->setUser($user);
        $api = $this->getJson('/api/sales_comparison/all?month=2026-12&base=2026-11&cut=2026-12-14')->assertOk()->json('data.comparison');
        $this->assertSame($this->data('month=2026-12&base=2026-11&cut=2026-12-14')['total'], $api['total']);
        $this->getJson('/api/sales_comparison/all?month=2026-12&cut=2026-12-15')->assertStatus(422)->assertJsonValidationErrors('cut');
    }

    public function test_cada_documento_cuenta_en_su_fecha_como_el_reporte_de_siigo(): void
    {
        $this->siigo([
            // Black Friday: creada el 29 de noviembre con fecha del 2 de diciembre
            '2025-11-29' => [['12:00:00', 700, 3, null, null, '2025-12-02'], ['13:00:00', 60, 3]],
            '2025-12-05' => [['10:00:00', 400, 3]],
            // Creada después del corte con fecha de antes: también cuenta, como en el reporte
            '2025-12-20' => [['10:00:00', 30, 3, null, null, '2025-12-10']],
            // Fechada después del corte: no cuenta
            '2025-12-12' => [['10:00:00', 80, 3, null, null, '2025-12-16']],
            // Una nota crédito sin centro de costo no aparece en el reporte por centro de costo
            '2025-12-06' => [['10:00:00', 50, 3, 0, 'nc']],
        ]);
        $sales = app(SiigoSalesCacheService::class);
        $sales->refreshMonth('2025-11', null, true);
        $sales->refreshMonth('2025-12', null, true);

        $data = $this->data('month=2026-12&cut=2026-12-14');
        $alegra = collect($data['stores'])->firstWhere('id', 3);

        $this->assertEquals(400 + 700 + 30, $alegra['last_year']);
        $this->assertEquals(700, $data['periods']['last_year']['daily'][2]);
    }
}
