<?php

namespace Tests\Feature\Integration;

use App\Exports\SalesBudgetMultiSheetExport;
use App\Jobs\CloseSalesDaySiigoJob;
use App\Jobs\SendSalesBudgetTemplateSiigoJob;
use App\Jobs\SyncUnicoSiigoJob;
use App\Mail\SalesBudgetAccessLinkMail;
use App\Mail\SalesBudgetTemplateMail;
use App\Mail\SalesComplianceAccessLinkMail;
use App\Services\SalesBudget\SalesAccumulatedService;
use App\Services\SalesBudget\SalesBudgetImportService;
use App\Services\SalesBudget\SalesBudgetStore;
use App\Services\SalesBudget\SalesBudgetTemplateService;
use App\Services\SalesBudget\SalesComplianceService;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Maatwebsite\Excel\Excel as Format;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/** Cumplimiento de ventas y carga del presupuesto. Siigo siempre simulado y las cachés en memoria. */
class SalesComplianceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cache.default' => 'array',
            'siigo.sales_compliance.sales_store' => 'array',
            'siigo.sales_compliance.budget_store' => 'array',
        ]);
        Storage::fake('local');

        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'],
            ['id' => 24, 'name' => 'PORTAL'],
            ['id' => 31, 'name' => 'WEB'],
            ['id' => 70, 'name' => 'TRANSITO ALEGRA'],
        ]));
    }

    /** Documentos de Siigo por fecha: [fecha => [[hora, total, bodegas, centro de costo, es nota crédito, pares por bodega, vendedor]]]. */
    private function siigo(array $days): void
    {
        $this->mock(SiigoClient::class, function ($mock) use ($days) {
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(function ($endpoint, $query) use ($days) {
                $credit = str_contains($endpoint, 'credit-notes');

                return collect($days[$query['created_start']] ?? [])
                    ->filter(fn ($d) => ($d[4] ?? false) === $credit)
                    ->map(fn ($d) => [
                        'total' => $d[1],
                        'cost_center' => $d[3] ?? 197,
                        'seller' => $d[6] ?? null,
                        'metadata' => ['created' => "{$query['created_start']}T{$d[0]}.12"],
                        'items' => array_map(fn ($id) => ['code' => 'A1', 'warehouse' => ['id' => $id], 'total' => $d[1], 'quantity' => $d[5] ?? 1], $d[2]),
                    ])->values()->all();
            });
        });
    }

    private function budget(string $date, array $amounts): void
    {
        app(SalesBudgetStore::class)->save(substr($date, 0, 7), collect($amounts)
            ->map(fn ($amount) => ['name' => 'x', 'total' => $amount, 'days' => [$date => ['percent' => 1, 'amount' => $amount]]])
            ->all());
    }

    private function signed(string $route): string
    {
        return URL::temporarySignedRoute($route, now()->addDay());
    }

    // ------------------------------------------------------------------ Tablero

    public function test_los_cortes_incluyen_la_hora_exacta_y_restan_las_notas_credito(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->budget('2026-12-10', [3 => 1000]);
        $this->siigo(['2026-12-10' => [
            ['12:00:00', 150, [3]],
            ['12:00:01', 100, [3]],
            ['13:00:00', 50, [3], 197, true],
            ['23:59:59', 800, [3]],
            ['15:00:00', 999, [31]],
            ['15:00:00', 999, [70]],
        ]]);

        $day = app(SalesComplianceService::class)->day('2026-12-10');
        $alegra = $day['stores'][0];

        $this->assertSame('3 - ALEGRA', $alegra['name']);
        $this->assertSame([15.0, 20.0, 20.0, 20.0, 100.0], array_column($alegra['cuts'], 'percent'));
        // Ritmo de cada tramo: 15 de 15, 5 de 15, 0 de 15, 0 de 25 y 80 de 30 puntos
        $this->assertSame([100.0, 33.0, 0.0, 0.0, 267.0], array_column($alegra['cuts'], 'rhythm'));
        $this->assertSame([0.0, -67.0, -33.0, 0.0, 267.0], array_column($alegra['cuts'], 'trend'));
        $this->assertSame([1, 5, 5, 5, 1], array_column($alegra['cuts'], 'level'));
        $this->assertSame(3, $alegra['invoices']);
        // WEB y tránsito no cuentan; las tiendas salen en el orden fijo del reporte
        $this->assertSame(['3 - ALEGRA', '24 - PORTAL'], array_column($day['stores'], 'name'));
        $this->assertEquals(1000, $day['total']['total']);
    }

    public function test_la_flecha_mide_el_ritmo_del_tramo_y_no_el_acumulado(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->budget('2026-12-10', [3 => 1000]);
        // Cumple a las 12; de 12 a 2 hace 7,5 de los 15 puntos; de 2 a 4 hace 22,5
        $this->siigo(['2026-12-10' => [['11:00:00', 150, [3]], ['13:00:00', 75, [3]], ['15:00:00', 225, [3]]]]);

        $day = app(SalesComplianceService::class)->day('2026-12-10');
        $cuts = $day['stores'][0]['cuts'];

        $this->assertSame([100.0, 50.0, 150.0], array_slice(array_column($cuts, 'rhythm'), 0, 3));
        $this->assertSame([0.0, -50.0, 100.0], array_slice(array_column($cuts, 'trend'), 0, 3));
        $this->assertSame([15.0, 13.5, 12.75, 11.25], $day['color_ranges'][0]['minimums']);
        $this->assertSame([100.0, 90.0, 85.0, 74.0], $day['color_ranges'][4]['minimums']);
    }

    public function test_un_tramo_que_apenas_empieza_no_mide_ritmo(): void
    {
        $this->travelTo('2026-12-11 12:05:00');
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['11:00:00', 150, [3]], ['12:03:00', 60, [3]]]]);

        $cuts = app(SalesComplianceService::class)->day('2026-12-11')['stores'][0]['cuts'];

        $this->assertSame(100.0, $cuts[0]['rhythm']);
        $this->assertNull($cuts[1]['rhythm']);
    }

    public function test_los_colores_usan_los_rangos_del_reporte(): void
    {
        $level = new \ReflectionMethod(SalesComplianceService::class, 'level');
        $of = fn (float $percent, float $expected) => $level->invoke(app(SalesComplianceService::class), $percent, $expected);

        // 12 PM: azul desde 15, verde desde 13,5, naranja desde 12,75, amarillo desde 11,25
        $this->assertSame([1, 2, 2, 3, 4, 4, 5], array_map(fn ($p) => $of($p, 15), [15, 14.9, 13.5, 12.8, 12.7, 11.3, 11.2]));
        // Día completo: azul 100, verde 90, naranja 85, amarillo 74
        $this->assertSame([1, 2, 2, 3, 3, 4, 4, 5], array_map(fn ($p) => $of($p, 100), [100, 99.9, 90, 89.9, 85, 84.9, 74, 73.9]));
    }

    public function test_hoy_compara_con_lo_que_se_deberia_llevar_a_esta_hora(): void
    {
        $this->travelTo('2026-12-11 11:00:00');
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo([
            '2026-12-11' => [['10:30:00', 120, [3]]],
            '2026-12-04' => [['10:00:00', 40, [3]], ['18:00:00', 500, [3]]],
        ]);

        $day = app(SalesComplianceService::class)->day('2026-12-11');

        $this->assertSame('en curso', $day['cuts'][0]['state']);
        // Abren a las 7: a las 11 han pasado 4 de las 5 horas del tramo, 12 de los 15 puntos
        $this->assertSame(12.0, $day['cuts'][0]['expected']);
        $this->assertSame('pendiente', $day['cuts'][1]['state']);
        $this->assertSame(1, $day['stores'][0]['level']);
        $this->assertNull($day['stores'][0]['cuts'][1]);
        // Le tocan 120 de los 1000 y lleva 120
        $this->assertEquals(120, $day['stores'][0]['budget_now']);
        $this->assertEquals(0, $day['stores'][0]['difference']);
        // La semana pasada, solo hasta esta misma hora
        $this->assertEquals(40, $day['last_week']['total']);
    }

    public function test_un_documento_con_bodegas_de_dos_tiendas_cuenta_para_la_que_lo_hizo(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->siigo(['2026-12-10' => [
            ['11:00:00', 500, [24], 491],
            ['12:00:00', 300, [3], 197],
            ['13:00:00', 100, [24, 3], 197, true],
        ]]);

        $stores = collect(app(SalesComplianceService::class)->day('2026-12-10')['stores'])->keyBy('store');

        $this->assertEquals(200, $stores['ALEGRA']['total']);
        $this->assertEquals(500, $stores['PORTAL']['total']);
        $this->assertNull($stores['ALEGRA']['percent']);
    }

    public function test_la_diferencia_de_hoy_es_contra_lo_que_toca_a_esta_hora(): void
    {
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['10:30:00', 50, [3]], ['13:00:00', 200, [3]]]]);
        $store = function (string $at): array {
            $this->travelTo($at);

            return app(SalesComplianceService::class)->day('2026-12-11')['stores'][0];
        };

        // De madrugada no debe nada todavía
        $early = $store('2026-12-11 02:23:00');
        $this->assertEquals(0, $early['budget_now']);
        $this->assertNull($early['difference']);
        $day = app(SalesComplianceService::class)->day('2026-12-11');
        $this->assertSame('7 AM', $day['opens_at']);
        $this->assertSame(['pendiente'], array_values(array_unique(array_column($day['cuts'], 'state'))));

        // Abren a las 7: a las 8 ya le tocan 3 puntos
        $this->assertEquals(30, $store('2026-12-11 08:00:00')['budget_now']);
        $this->assertEquals([150, -100], array_values(array_intersect_key($store('2026-12-11 12:00:00'), ['budget_now' => 1, 'difference' => 1])));
        $this->assertEquals([300, -50], array_values(array_intersect_key($store('2026-12-11 14:00:00'), ['budget_now' => 1, 'difference' => 1])));
        // Al otro día, contra el presupuesto completo
        $this->assertEquals([1000, -750], array_values(array_intersect_key($store('2026-12-12 09:00:00'), ['budget_now' => 1, 'difference' => 1])));
    }

    public function test_el_filtro_muestra_y_totaliza_solo_las_tiendas_elegidas(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->budget('2026-12-10', [3 => 1000, 24 => 2000]);
        $this->siigo(['2026-12-10' => [['11:00:00', 500, [3]], ['11:00:00', 800, [24]]], '2026-12-03' => [['11:00:00', 70, [3]], ['11:00:00', 90, [24]]]]);
        $url = $this->signed('siigo.sales_compliance_data') . '&date=2026-12-10';

        $this->getJson($url)->assertOk()->assertJsonPath('total.total', 1300)->assertJsonCount(2, 'stores');
        $this->getJson("{$url}&stores=24")->assertOk()
            ->assertJsonCount(1, 'stores')
            ->assertJsonPath('stores.0.name', '24 - PORTAL')
            ->assertJsonPath('total.total', 800)
            ->assertJsonPath('total.budget', 2000)
            ->assertJsonPath('last_week.total', 90)
            ->assertJsonCount(2, 'options');
        $this->getJson("{$url}&stores=3,24")->assertJsonCount(2, 'stores');
        $this->getJson("{$url}&stores=abc")->assertStatus(422);
    }

    public function test_el_corte_se_cierra_cuando_los_datos_pasan_su_hora(): void
    {
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['11:00:00', 100, [3]], ['11:59:30', 50, [3]], ['12:03:00', 30, [3]]]]);

        // Los datos de las 11:58 se muestran hasta las 12 en punto: el corte de las 12 sigue abierto
        $this->travelTo('2026-12-11 11:58:00');
        app(SalesComplianceService::class)->day('2026-12-11');
        $this->travelTo('2026-12-11 11:59:59');
        $this->assertSame('en curso', app(SalesComplianceService::class)->day('2026-12-11')['cuts'][0]['state']);

        // A las 12:05 se vuelve a consultar: las 12 queda fija y empieza a correr las 2
        $this->travelTo('2026-12-11 12:05:00');
        $day = app(SalesComplianceService::class)->day('2026-12-11');
        $this->assertSame(['cerrado', 'en curso', 'pendiente', 'pendiente', 'pendiente'], array_column($day['cuts'], 'state'));
        $this->assertSame(15.0, $day['stores'][0]['cuts'][0]['percent']);
        $this->assertSame(18.0, $day['stores'][0]['cuts'][1]['percent']);
        $this->assertNull($day['stores'][0]['cuts'][2]);
    }

    public function test_a_las_10_de_la_noche_la_meta_es_el_100_y_las_ventas_siguen_sumando(): void
    {
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['17:00:00', 700, [3]], ['21:30:00', 100, [3]], ['22:40:00', 150, [3]]]]);
        $day = fn (string $at) => [$this->travelTo($at), app(SalesComplianceService::class)->day('2026-12-11')][1];

        // A las 8 va en la mitad del último tramo (70% a 100%)
        $this->assertEquals(85, $day('2026-12-11 20:00:00')['cuts'][4]['expected']);

        $ten = $day('2026-12-11 22:00:00');
        $this->assertEquals([100, 800, 1000], [$ten['cuts'][4]['expected'], $ten['stores'][0]['total'], $ten['stores'][0]['budget_now']]);

        // Después de las 10 la meta no sube más, pero lo vendido sigue contando en el cierre
        $late = $day('2026-12-11 23:00:00');
        $this->assertSame('en curso', $late['cuts'][4]['state']);
        $this->assertEquals([100, 950, 950, 95], [$late['cuts'][4]['expected'], $late['stores'][0]['total'], $late['stores'][0]['cuts'][4]['amount'], $late['stores'][0]['percent']]);
        $this->assertSame(['12 PM', '2 PM', '4 PM', '6 PM', 'Cierre'], array_column($late['color_ranges'], 'label'));

        // Al otro día queda cerrado con todo lo vendido
        $closed = $day('2026-12-12 09:00:00');
        $this->assertSame('cerrado', $closed['cuts'][4]['state']);
        $this->assertEquals(950, $closed['stores'][0]['cuts'][4]['amount']);
    }

    public function test_se_actualiza_en_minutos_exactos_aunque_se_haya_consultado_hace_un_momento(): void
    {
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['15:00:00', 100, [3]]]]);
        $day = fn (string $time) => [$this->travelTo("2026-12-11 {$time}"), app(SalesComplianceService::class)->day('2026-12-11')][1];

        // Consultado a las 3:59: faltan 60 segundos (y uno de margen), no cinco minutos
        $this->assertSame(61, $day('15:59:00')['next_in']);
        // Recargar no reinicia la cuenta
        $this->assertSame(['2026-12-11 15:59:00', 31], [$day('15:59:30')['updated_at'], $day('15:59:30')['next_in']]);
        // A las 4:00 en punto se vuelve a consultar, y otra vez a las 4:05
        $this->assertSame(['2026-12-11 16:00:01', 300], [$day('16:00:01')['updated_at'], $day('16:00:01')['next_in']]);
        $this->assertSame('2026-12-11 16:00:01', $day('16:04:59')['updated_at']);
        $this->assertSame('2026-12-11 16:05:00', $day('16:05:00')['updated_at']);
    }

    // ------------------------------------------------------------------ Acumulado con la corrida de Único

    public function test_unico_envia_facturas_y_notas_credito_y_guarda_las_ventas_de_todas_las_tiendas(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-11 15:00:00');
        $sent = [];
        $document = fn (string $name, int $total, int $costCenter, int $warehouse) => [
            'name' => $name, 'date' => '2026-12-11', 'total' => $total, 'cost_center' => $costCenter,
            'customer' => ['identification' => '1'], 'metadata' => ['created' => '2026-12-11T11:00:00.5'],
            'items' => [['code' => 'A', 'description' => 'REF-NEGRO-CAT-38', 'quantity' => 1, 'price' => $total, 'total' => $total, 'warehouse' => ['id' => $warehouse]]],
        ];
        Http::fake(function ($request) use (&$sent, $document) {
            $url = $request->url();

            if (str_contains($url, '/purchases')) {
                $sent = [...$sent, ...$request['purchases']];
            }

            return match (true) {
                str_contains($url, '/v1/invoices') => Http::response(['results' => [$document('FV-1', 500, 704, 51), $document('FV-2', 300, 197, 3)]]),
                str_contains($url, '/v1/credit-notes') => Http::response(['results' => [$document('NC-1', 100, 704, 51)]]),
                str_contains($url, '/auth') => Http::response(['access_token' => 't', 'data' => ['access_token' => 't']]),
                default => Http::response(['data' => []]),
            };
        });
        $run = fn (array $params) => (new SyncUnicoSiigoJob($params + ['page' => 1, 'page_size' => 100, 'created_end' => '2026-12-11 23:59:59']))->handle();

        // Un rango parcial no sirve para el acumulado
        $run(['created_start' => '2026-12-11 10:00:00']);
        $this->assertFalse(Cache::store('array')->has('SIIGO:SALES:DAY:2026-12-11'));

        $sent = [];
        $run(['created_start' => '2026-12-11 00:00:00']);

        // A Único van las facturas y las notas crédito (en negativo) de su centro comercial, no las de otras tiendas
        $this->assertSame(['FV-1', 'NC-1'], array_column($sent, 'purchase_number'));
        $this->assertSame([500, -100], array_column($sent, 'purchase_total'));
        // Al tablero, todas las tiendas con las notas crédito restadas
        $saved = Cache::store('array')->get('SIIGO:SALES:DAY:2026-12-11');
        $this->assertEquals([[51, 500.0], [3, 300.0], [51, -100.0]], array_map(fn ($m) => [$m[1], $m[2]], $saved['movements']));
    }

    public function test_el_cierre_del_ultimo_dia_deja_el_mes_sincronizado_sin_repetir_consultas(): void
    {
        $asked = [];
        $this->mock(SiigoClient::class, function ($mock) use (&$asked) {
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(function ($endpoint, $query) use (&$asked) {
                $asked[] = $query['created_start'];

                return [];
            });
        });

        $this->travelTo('2027-02-28 01:00:00');
        CloseSalesDaySiigoJob::dispatchSync('2027-02-27');
        $this->assertCount(27, array_unique($asked));
        $this->assertFalse(app(SiigoSalesCacheService::class)->hasMonth('2027-02'));

        $asked = [];
        $this->travelTo('2027-03-01 01:00:00');
        CloseSalesDaySiigoJob::dispatchSync('2027-02-28');
        $this->assertSame(['2027-02-28'], array_values(array_unique($asked)));
        $this->assertTrue(app(SiigoSalesCacheService::class)->hasMonth('2027-02'));
    }

    public function test_muestra_los_productos_por_ticket_sin_contar_bolsas(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->siigo(['2026-12-10' => [
            ['12:00:00', 300, [3], 197, false, 3],
            ['13:00:00', 100, [3], 197, false, 1],
            ['14:00:00', 50, [3], 197, true, 1],
        ]]);

        $day = app(SalesComplianceService::class)->day('2026-12-10', [3]);

        // 4 pares en 2 facturas; la nota crédito no cuenta
        $this->assertSame(2.0, $day['stores'][0]['units_per_ticket']);
        $this->assertSame(2.0, $day['total']['units_per_ticket']);

        // Las bolsas no son producto
        $document = ['total' => 10, 'items' => [['code' => 'G18022025', 'quantity' => 5], ['code' => 'A1', 'quantity' => 2]], 'metadata' => ['created' => '2026-12-10T10:00:00']];
        $this->assertSame(2, app(SiigoSalesCacheService::class)->summarize($document, false)['units']);
    }

    // ------------------------------------------------------------------ Acumulado del mes

    public function test_el_acumulado_compara_con_el_presupuesto_a_esta_hora_y_proyecta_con_el_año_pasado(): void
    {
        $this->travelTo('2026-12-03 11:00:00');
        app(SalesBudgetStore::class)->save('2026-12', [
            3 => ['name' => 'x', 'total' => 3000, 'days' => [
                '2026-12-01' => ['percent' => 10, 'amount' => 300],
                '2026-12-02' => ['percent' => 10, 'amount' => 300],
                '2026-12-03' => ['percent' => 10, 'amount' => 1000],
                '2026-12-04' => ['percent' => 70, 'amount' => 1400],
            ]],
        ]);
        $this->siigo([
            '2025-12-01' => [['10:00:00', 100, [3]]],
            '2025-12-03' => [['10:00:00', 100, [3]], ['15:00:00', 300, [3]]],
            '2025-12-20' => [['12:00:00', 500, [3]], ['12:00:00', 999, [24], 491]],
            '2026-12-01' => [['12:00:00', 200, [3]]],
            '2026-12-02' => [['12:00:00', 250, [3]], ['13:00:00', 50, [3], 197, true]],
            '2026-12-03' => [['10:30:00', 150, [3]], ['10:40:00', 70, [24], 491]],
        ]);
        // El año pasado, sincronizado como mes cerrado
        app(SiigoSalesCacheService::class)->refreshMonth('2025-12');

        $month = app(SalesAccumulatedService::class)->month('2026-12-03');
        $alegra = collect($month['stores'])->firstWhere('id', 3);
        $portal = collect($month['stores'])->firstWhere('id', 24);

        // Vendió 200 + 250 - 50 + 150; le tocaban 300 + 300 y de hoy 12% de 1000 (a las 11)
        $this->assertEquals(550, $alegra['sales']);
        $this->assertEquals(720, $alegra['budget']);
        $this->assertEquals(-170, $alegra['difference']);
        $this->assertSame(76.4, $alegra['percent']);
        $this->assertEquals(3000, $alegra['budget_month']);
        // El año pasado, al 3 a esta misma hora, llevaba 200 de 1000: la proyección es 550 / 20%
        $this->assertEquals(200, $alegra['last_year']);
        $this->assertEquals(1000, $alegra['last_year_month']);
        $this->assertSame(20.0, $alegra['share']);
        $this->assertEquals(2750, $alegra['projection']);
        $this->assertSame('store', $alegra['projection_basis']);
        // Portal no vendía a esta fecha: se proyecta con la proporción de las tiendas que sí (200 de 1000)
        $this->assertSame('total', $portal['projection_basis']);
        $this->assertEquals(350, $portal['projection']);
        $this->assertNull($portal['budget']);
        // El total: el cumplimiento solo de las tiendas con presupuesto y la venta de todas
        $this->assertEquals(620, $month['total']['sales']);
        $this->assertEquals(720, $month['total']['budget']);
        $this->assertSame('2025-12', $month['base']['month']);
        $this->assertTrue($month['base']['available']);
    }

    public function test_el_acumulado_de_un_dia_pasado_cuenta_todo_el_presupuesto_de_ese_dia(): void
    {
        $this->travelTo('2026-12-05 09:00:00');
        $this->budget('2026-12-03', [3 => 1000]);
        $this->siigo(['2026-12-03' => [['21:00:00', 800, [3]]]]);

        $month = app(SalesAccumulatedService::class)->month('2026-12-03', [3]);

        $this->assertEquals(1000, $month['total']['budget']);
        $this->assertSame(80.0, $month['total']['percent']);
        // El año pasado no está sincronizado ni guardado: no hay proyección
        $this->assertFalse($month['base']['available']);
        $this->assertNull($month['total']['projection']);
    }

    public function test_el_acumulado_de_un_mes_viejo_sin_sincronizar_avisa_y_no_muestra_ceros(): void
    {
        $this->travelTo('2026-12-21 09:00:00');
        $this->siigo([]);

        $this->getJson($this->signed('siigo.sales_compliance_accumulated') . '&date=2026-07-15')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Ese mes no está sincronizado: no se puede sumar desde aquí. Elige un mes más reciente.');
    }

    public function test_la_tienda_nueva_se_proyecta_igual_aunque_se_filtre_sola(): void
    {
        $this->travelTo('2026-12-03 11:00:00');
        $this->siigo([
            '2025-12-03' => [['10:00:00', 200, [3]]],
            '2025-12-20' => [['12:00:00', 800, [3]]],
            '2026-12-03' => [['10:30:00', 70, [24], 491]],
        ]);
        app(SiigoSalesCacheService::class)->refreshMonth('2025-12');

        $alone = app(SalesAccumulatedService::class)->month('2026-12-03', [24]);

        $this->assertSame(['24 - PORTAL'], array_column($alone['stores'], 'name'));
        $this->assertSame('total', $alone['stores'][0]['projection_basis']);
        $this->assertEquals(350, $alone['stores'][0]['projection']);
    }

    public function test_si_el_mes_base_no_tiene_ese_dia_se_toma_completo(): void
    {
        $this->travelTo('2027-03-30 10:00:00');
        $this->siigo([
            '2027-02-10' => [['09:00:00', 400, [3]]],
            '2027-02-28' => [['20:00:00', 100, [3]]],
            '2027-03-30' => [['09:00:00', 50, [3]]],
        ]);
        app(SiigoSalesCacheService::class)->refreshMonth('2027-02');

        $month = app(SalesAccumulatedService::class)->month('2027-03-30', [3], '2027-02');

        // Febrero no tiene 30: cuenta completo, también lo de las 8 p. m. del 28
        $this->assertEquals(500, $month['stores'][0]['last_year']);
        $this->assertFalse($month['base']['until_clock']);
    }

    // ------------------------------------------------------------------ Cortes 360

    public function test_los_cortes_terminan_el_dia_de_la_semana_del_fin_de_mes_y_el_primero_dura_al_menos_7_dias(): void
    {
        $range = fn (string $month) => array_map(fn ($c) => substr($c['from'], 8) . '-' . substr($c['to'], 8), \App\Services\SalesBudget\SalesCutsService::cuts($month));

        // Diciembre 2026 empieza martes y termina jueves: del 1 al 10 y luego de 7 en 7
        $this->assertSame(['01-10', '11-17', '18-24', '25-31'], $range('2026-12'));
        // Febrero 2027 (28 días, termina domingo): cuatro cortes exactos de 7
        $this->assertSame(['01-07', '08-14', '15-21', '22-28'], $range('2027-02'));
        // Meses de 30 y 29 días: el primer corte dura 9 y 8 días
        $this->assertSame(['01-09', '10-16', '17-23', '24-30'], $range('2026-11'));
        $this->assertSame(['01-08', '09-15', '16-22', '23-29'], $range('2028-02'));
    }

    public function test_los_cortes_cuentan_las_facturas_360_de_cada_tienda(): void
    {
        $this->travelTo('2026-12-12 09:00:00');
        $this->siigo([
            // 3 pares y $250.000: nivel 1 y 1 = 1
            '2026-12-02' => [['10:00:00', 250000, [3], 197, false, 3]],
            // 6 pares y $650.000: nivel 2 y 3 = 2,5
            '2026-12-11' => [['10:00:00', 650000, [3], 197, false, 6], ['11:00:00', 90000, [3], 197, false, 1]],
            // No es 360: 2 pares
            '2026-12-12' => [['08:00:00', 500000, [3], 197, false, 2]],
        ]);

        $data = app(\App\Services\SalesBudget\SalesCutsService::class)->month('2026-12-12', [3]);
        $alegra = $data['stores'][0];

        $this->assertSame(['cerrado', 'en curso', 'pendiente', 'pendiente'], array_column($data['cuts'], 'state'));
        $this->assertSame(1.0, $alegra['cuts'][0]['score']);
        $this->assertSame(2.5, $alegra['cuts'][1]['score']);
        $this->assertSame(1, $alegra['cuts'][1]['count360']);
        $this->assertSame(3, $alegra['cuts'][1]['invoices']);
        $this->assertNull($alegra['cuts'][2]);
        $this->assertSame(3.5, $alegra['score']);
        $this->assertTrue($data['complete']);
        // La misma regla del reporte 360
        $this->assertSame(0.0, SiigoSalesCacheService::score360(2, 900000));
        $this->assertSame(6.0, SiigoSalesCacheService::score360(40, 5000000));
    }

    public function test_el_top_10_de_asesoras_ordena_por_suma_360_y_marca_empates(): void
    {
        $this->travelTo('2026-12-12 09:00:00');
        $this->mock(SiigoClient::class, function ($mock) {
            $days = [
                '2026-12-02' => [['10:00:00', 650000, [3], 197, false, 6, 11], ['11:00:00', 250000, [3], 197, false, 3, 12], ['12:00:00', 250000, [24], 491, false, 3, 13]],
                '2026-12-11' => [['10:00:00', 250000, [3], 197, false, 3, 12]],
            ];
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(function ($endpoint, $query) use ($days) {
                if (str_contains($endpoint, 'users')) {
                    return [['id' => 11, 'first_name' => 'ANA', 'last_name' => 'RUIZ'], ['id' => 12, 'first_name' => 'luz', 'last_name' => 'díaz'], ['id' => 13, 'first_name' => 'Eva', 'last_name' => 'Paz']];
                }

                return collect($days[$query['created_start']] ?? [])->filter(fn ($d) => !str_contains($endpoint, 'credit'))->map(fn ($d) => [
                    'total' => $d[1], 'cost_center' => $d[3], 'seller' => $d[6],
                    'metadata' => ['created' => "{$query['created_start']}T{$d[0]}.12"],
                    'items' => array_map(fn ($id) => ['code' => 'A1', 'warehouse' => ['id' => $id], 'total' => $d[1], 'quantity' => $d[5]], $d[2]),
                ])->values()->all();
            });
        });

        $data = app(\App\Services\SalesBudget\SalesCutsService::class)->month('2026-12-12');
        $first = $data['rankings'][0];

        // Corte 1: Ana 2,5; Luz y Eva 1 (empatadas)
        $this->assertSame(['Ana Ruiz', 'Eva Paz', 'Luz Díaz'], array_column($first, 'name'));
        $this->assertSame([170000, 130000, 110000], array_column($first, 'prize'));
        $this->assertSame([false, true, true], array_column($first, 'tie'));
        $this->assertSame('3 - ALEGRA', $first[0]['store']);
        // Corte 2 solo Luz; en el mes, Luz suma 2 y queda segunda
        $this->assertSame(['Luz Díaz'], array_column($data['rankings'][1], 'name'));
        $this->assertSame(['Ana Ruiz', 'Luz Díaz', 'Eva Paz'], array_column($data['rankings']['month'], 'name'));
        $this->assertTrue($data['sellers_complete']);
    }

    public function test_el_reporte_de_cada_hora_envia_la_imagen_del_tablero(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-11 15:00:00');
        $this->budget('2026-12-11', [3 => 1000]);
        $this->siigo(['2026-12-11' => [['10:00:00', 400, [3]]]]);

        $this->artisan('siigo:sales-compliance-report')->assertSuccessful();

        Mail::assertSent(\App\Mail\SalesComplianceReportMail::class, function ($mail) {
            $built = $mail->build();

            return $mail->hasTo('ingenieria@revent.com.co')
                && str_starts_with($mail->image, "\x89PNG")
                && str_contains($built->subject, 'Cumplimiento de ventas 11/12')
                && count($built->rawAttachments) === 1;
        });
    }

    public function test_el_reporte_sale_cada_hora_en_punto_de_8_a_22(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->first(fn ($e) => str_contains($e->command, 'siigo:sales-compliance-report'));

        // Cada hora en punto; el horario (between 08:00 y 22:00) lo evalúa Laravel con la hora en que corre schedule:run
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    // ------------------------------------------------------------------ Acceso

    public function test_solo_se_entra_con_el_enlace_firmado(): void
    {
        $this->siigo([]);

        foreach (['sales_compliance', 'sales_compliance_data', 'sales_compliance_accumulated', 'sales_compliance_cuts', 'sales_budget', 'sales_budget_status', 'sales_budget_template'] as $route) {
            $this->get(route("siigo.{$route}"))->assertForbidden();
        }
        $this->post(route('siigo.sales_budget_confirm'))->assertForbidden();

        $this->get($this->signed('siigo.sales_compliance'))->assertOk();
        $this->getJson($this->signed('siigo.sales_compliance_data') . '&date=' . now()->toDateString())->assertOk();
        // La fecha de comparación y el mes con que se proyecta van fuera de la firma
        $this->getJson($this->signed('siigo.sales_compliance_data') . '&date=' . now()->toDateString() . '&compare=' . now()->subWeek()->toDateString())->assertOk();
        $this->getJson($this->signed('siigo.sales_compliance_accumulated') . '&date=' . now()->toDateString() . '&base=' . now()->subYear()->format('Y-m') . '&stores=3')->assertOk();
        $this->getJson($this->signed('siigo.sales_compliance_accumulated') . '&date=' . now()->toDateString() . '&base=' . now()->format('Y-m'))->assertStatus(422);
        $this->getJson($this->signed('siigo.sales_compliance_data') . '&date=' . now()->addDay()->toDateString())->assertStatus(422);

        $expired = $this->signed('siigo.sales_compliance');
        $this->travel(25)->hours();
        $this->get($expired)->assertForbidden();
    }

    public function test_el_enlace_solo_se_envia_a_correos_autorizados(): void
    {
        Mail::fake();
        // El límite de solicitudes por minuto no es lo que se prueba aquí
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $ask = fn (string $module, string $email) => $this->post(route("siigo.{$module}_send_access_link"), ['email' => $email]);

        // Ver el tablero: cualquier correo de la empresa
        foreach (['alguien@gmail.com', 'alegra@revent.com.co.otro.com', 'alegra@norevent.com.co'] as $email) {
            $ask('sales_compliance', $email)->assertSessionHasErrors('email');
        }
        // Cargar el presupuesto: solo la lista
        foreach (['alegra@revent.com.co', 'operaciones@revent.com.co', 'inventario@revent.com.co'] as $email) {
            $ask('sales_budget', $email)->assertSessionHasErrors('email');
        }
        Mail::assertNothingSent();

        $this->app['session']->flush();
        $ask('sales_compliance', 'Alegra@revent.com.co')->assertSessionHas('status');
        Mail::assertSent(SalesComplianceAccessLinkMail::class, 1);
        $ask('sales_budget', 'leanmanagement@revent.com.co')->assertSessionHas('status');
        Mail::assertSent(SalesBudgetAccessLinkMail::class, 1);
    }

    // ------------------------------------------------------------------ Presupuesto

    /** Enero 2026 con ventas de Alegra todos los días; Portal no existía. */
    private function template(callable $fill): string
    {
        $this->travelTo('2026-12-11 09:00:00');
        $days = [];
        for ($d = 1; $d <= 31; $d++) {
            $days[sprintf('2026-01-%02d', $d)] = [['12:00:00', $d * 100, [3]]];
        }
        $this->siigo($days);
        app(SiigoSalesCacheService::class)->refreshMonth('2026-01');

        $path = tempnam(sys_get_temp_dir(), 'pre') . '.xlsx';
        file_put_contents($path, Excel::raw(new SalesBudgetMultiSheetExport('2027-01', '2026-01', app(SalesBudgetTemplateService::class)->build('2027-01')), Format::XLSX));

        $book = IOFactory::load($path);
        $fill($book->getSheetByName('presupuesto'), $book->getSheetByName('dias'));
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($path);

        return $path;
    }

    public function test_los_dias_sin_cambiar_se_ajustan_y_suman_el_total_exacto(): void
    {
        $path = $this->template(function ($totals, $days) {
            $totals->setCellValue('D2', 30000001);
            $totals->setCellValue('D3', 31000000);
            $days->setCellValue('H2', 0.5);
        });

        $result = app(SalesBudgetImportService::class)->read($path);

        $this->assertSame([], $result['errors']);
        $this->assertSame('2027-01', $result['month']);
        $alegra = $result['stores'][3]['days'];
        $this->assertCount(31, $alegra);
        $this->assertSame(0.5, $alegra['2027-01-01']['percent']);
        $this->assertSame(30000001, array_sum(array_column($alegra, 'amount')));
        // El día 31 pesaba 31 de los 495 que quedan libres (496 menos el día 1)
        $this->assertEqualsWithDelta(0.5 * 31 / 495, $alegra['2027-01-31']['percent'], 0.00001);
        // Portal no tiene historia: toma el porcentaje promedio de las demás
        $this->assertEqualsWithDelta(31 / 496, $result['stores'][24]['days']['2027-01-31']['percent'], 0.00001);
    }

    public function test_si_ya_hay_presupuesto_la_plantilla_sale_con_el_y_se_puede_cambiar_un_dia(): void
    {
        $this->travelTo('2026-12-11 09:00:00');
        $this->siigo([]);
        // Alegra ya tiene presupuesto: 1.000 el día 1 y 100 cada uno de los otros 30 días
        $days = [];
        for ($d = 1; $d <= 31; $d++) {
            $days[sprintf('2027-01-%02d', $d)] = ['percent' => 0, 'amount' => $d === 1 ? 1000 : 100];
        }
        app(SalesBudgetStore::class)->save('2027-01', [3 => ['name' => 'x', 'total' => 4000, 'days' => $days]]);

        $path = tempnam(sys_get_temp_dir(), 'pre') . '.xlsx';
        file_put_contents($path, app(SalesBudgetTemplateService::class)->file('2027-01', null)['content']);
        $book = IOFactory::load($path);
        $totals = $book->getSheetByName('presupuesto');
        $sheet = $book->getSheetByName('dias');

        // Sale con el total y el porcentaje de cada día; la tienda sin presupuesto, vacía
        $this->assertSame(4000, $totals->getCell('D2')->getValue());
        $this->assertNull($totals->getCell('D3')->getValue());
        $this->assertSame('porcentaje_cargado', $sheet->getCell('E1')->getValue());
        $this->assertEqualsWithDelta(0.25, $sheet->getCell('E2')->getValue(), 0.0000001);

        // Cargada sin cambios (a la tienda nueva se le pone su total), lo que ya estaba queda igual
        $totals->setCellValue('D3', 3100);
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($path);
        $same = app(SalesBudgetImportService::class)->read($path);
        $this->assertSame([], $same['errors']);
        $this->assertSame(1000, $same['stores'][3]['days']['2027-01-01']['amount']);
        $this->assertSame(100, $same['stores'][3]['days']['2027-01-31']['amount']);
        $this->assertSame(4000, array_sum(array_column($same['stores'][3]['days'], 'amount')));

        // Se cambia solo el día 1 al 10%: los otros se reparten el resto en la misma proporción que tenían
        $sheet->setCellValue('H2', 0.1);
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($path);
        $changed = app(SalesBudgetImportService::class)->read($path)['stores'][3]['days'];

        $this->assertSame(400, $changed['2027-01-01']['amount']);
        $this->assertSame(120, $changed['2027-01-31']['amount']);
    }

    public function test_las_columnas_se_leen_por_el_encabezado_y_no_por_la_letra(): void
    {
        $fill = function ($totals, $days) {
            $totals->setCellValue('D2', 30000001);
            $totals->setCellValue('D3', 31000000);
            $days->setCellValue('H2', 0.5);
        };
        $old = function ($totals, $days) use ($fill) {
            $fill($totals, $days);
            $days->insertNewColumnBefore('F');
            $days->setCellValue('F1', 'porcentaje_mismo_dia_semana');
            $days->setCellValue('F2', 0.0281);
        };
        $import = app(SalesBudgetImportService::class);

        $this->assertNotContains('porcentaje_mismo_dia_semana', IOFactory::load($this->template($fill))->getSheetByName('dias')->rangeToArray('A1:K1')[0]);
        $this->assertSame($import->read($this->template($fill)), $import->read($this->template($old)));
    }

    public function test_avisa_los_errores_y_no_guarda(): void
    {
        $path = $this->template(function ($totals, $days) {
            $totals->setCellValue('D2', 1000);
            $totals->setCellValue('B3', '3-ALEGRA');
            $days->setCellValue('H2', 0.7);
            $days->setCellValue('H3', 0.7);
        });

        $errors = implode(' ', app(SalesBudgetImportService::class)->read($path)['errors']);

        $this->assertStringContainsString('está repetida', $errors);
        $this->assertStringContainsString('más del 100%', $errors);
        $this->assertNull(app(SalesBudgetStore::class)->get('2027-01'));
    }

    public function test_se_revisa_y_luego_se_guarda(): void
    {
        $path = $this->template(function ($totals) {
            $totals->setCellValue('D2', 1000000);
            $totals->setCellValue('D3', 2000000);
        });

        $page = $this->post($this->signed('siigo.sales_budget_preview'), ['file' => new UploadedFile($path, 'p.xlsx', null, null, true)]);
        $page->assertOk()->assertSee('Revisa el presupuesto de 2027-01');
        $this->assertNull(app(SalesBudgetStore::class)->get('2027-01'));

        $this->post($this->signed('siigo.sales_budget_confirm'), ['key' => $page->viewData('preview')['key']])->assertRedirect();
        $this->assertSame(1000000, app(SalesBudgetStore::class)->get('2027-01')['stores'][3]['total']);

        // Si se borra la caché, se recupera de la copia en disco
        Cache::store('array')->flush();
        $this->assertSame(1000000, app(SalesBudgetStore::class)->get('2027-01')['stores'][3]['total']);
    }

    public function test_la_plantilla_de_una_tienda_se_carga_sin_tocar_las_demas(): void
    {
        $this->template(fn () => null);
        app(SalesBudgetStore::class)->save('2027-01', [24 => ['name' => 'PORTAL', 'total' => 777, 'days' => []]]);

        $response = $this->get($this->signed('siigo.sales_budget_template') . '&month=2027-01&warehouse=3');
        $response->assertOk()->assertDownload('presupuesto_ventas_2027-01_alegra.xlsx');
        $path = tempnam(sys_get_temp_dir(), 'pre') . '.xlsx';
        file_put_contents($path, $response->streamedContent());

        $book = IOFactory::load($path);
        $this->assertSame('3 - ALEGRA', $book->getSheetByName('presupuesto')->getCell('B2')->getValue());
        $this->assertSame('TOTAL', $book->getSheetByName('presupuesto')->getCell('B3')->getValue());
        $this->assertSame(32, $book->getSheetByName('dias')->getHighestDataRow());

        $book->getSheetByName('presupuesto')->setCellValue('D2', 5000000);
        $filled = tempnam(sys_get_temp_dir(), 'pre') . '.xlsx';
        (new Xlsx($book))->setPreCalculateFormulas(false)->save($filled);

        $page = $this->post($this->signed('siigo.sales_budget_preview'), ['file' => new UploadedFile($filled, 'p.xlsx', null, null, true)]);
        $page->assertOk()->assertSee('La otra tienda de este mes no cambia');
        $this->post($this->signed('siigo.sales_budget_confirm'), ['key' => $page->viewData('preview')['key']])->assertSessionHas('status', 'Presupuesto de 2027-01 guardado para 3 - ALEGRA.');

        $stores = app(SalesBudgetStore::class)->get('2027-01')['stores'];
        $this->assertSame(5000000, $stores[3]['total']);
        $this->assertSame(777, $stores[24]['total']);

        $this->get($this->signed('siigo.sales_budget_template') . '&month=2027-01&warehouse=31')->assertNotFound();
    }

    public function test_un_mes_sin_sincronizar_se_pide_por_correo(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-11 09:00:00');
        $sync = fn (string $month, array $data) => $this->postJson($this->signed('siigo.sales_budget_sync') . "&month={$month}", $data);

        $this->get($this->signed('siigo.sales_budget_template') . '&month=2027-01')->assertStatus(409);

        $sync('2027-01', [])->assertJsonValidationErrors('email');
        $sync('2027-01', ['email' => 'alguien@gmail.com'])->assertJsonValidationErrors('email');
        $sync('2027-01', ['email' => 'alegra@revent.com.co', 'warehouse' => 3])->assertOk()->assertJsonPath('job.state', 'en cola');
        // La misma solicitud no se repite; otra persona sí puede pedirla
        $sync('2027-01', ['email' => 'alegra@revent.com.co', 'warehouse' => 3])->assertOk();
        $sync('2027-01', ['email' => 'portal@revent.com.co', 'warehouse' => 24])->assertOk();
        Queue::assertPushedOn('reports', SendSalesBudgetTemplateSiigoJob::class);
        Queue::assertPushed(SendSalesBudgetTemplateSiigoJob::class, 2);

        $sync('2027-12', ['email' => 'alegra@revent.com.co'])->assertStatus(422);
    }

    public function test_el_job_sincroniza_y_envia_la_plantilla(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-11 09:00:00');
        $this->siigo(['2026-01-05' => [['12:00:00', 500, [3]]]]);

        SendSalesBudgetTemplateSiigoJob::dispatchSync('2027-01', 3, 'alegra@revent.com.co');

        Mail::assertSent(SalesBudgetTemplateMail::class, function ($mail) {
            $mail->build();

            return $mail->hasTo('alegra@revent.com.co')
                && $mail->rawAttachments[0]['name'] === 'presupuesto_ventas_2027-01_alegra.xlsx'
                && str_contains($mail->render(), '3 - ALEGRA');
        });

        $page = $this->get($this->signed('siigo.sales_budget'))->assertOk();
        $months = collect($page->viewData('syncedMonths'))->keyBy('month');
        $this->assertEquals(500, $months['2026-01']['synced']['total']);
        $this->assertNull($months['2026-02']['synced']);
    }

    public function test_si_siigo_falla_avisa_por_correo(): void
    {
        Mail::fake();
        $this->travelTo('2026-12-11 09:00:00');
        $this->mock(SiigoClient::class, fn ($mock) => $mock->shouldReceive('token')->andThrow(new \Exception('Siigo caído')));

        try {
            SendSalesBudgetTemplateSiigoJob::dispatchSync('2027-01', null, 'alegra@revent.com.co');
            $this->fail('El job debía fallar');
        } catch (\Exception $e) {
            $this->assertSame('Siigo caído', $e->getMessage());
        }

        Mail::assertSent(SalesBudgetTemplateMail::class, fn ($mail) => str_contains($mail->render(), 'No se pudieron traer de Siigo'));
        $this->assertSame('error', SendSalesBudgetTemplateSiigoJob::status('2026-01')['state']);
    }
}
