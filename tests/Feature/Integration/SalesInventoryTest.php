<?php

namespace Tests\Feature\Integration;

use App\Mail\SalesInventoryAccessLinkMail;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoReportService;
use App\Services\SiigoProductsCache;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Ventas contra inventario. Siigo siempre simulado y las cachés en memoria. */
class SalesInventoryTest extends TestCase
{
    use DatabaseTransactions;

    private array $rows;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'siigo.sales_compliance.sales_store' => 'array', 'siigo.sales_compliance.budget_store' => 'array']);
        Storage::fake('local');
        $this->travelTo('2026-12-14 15:00:00');

        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'], ['id' => 24, 'name' => 'PORTAL'], ['id' => 31, 'name' => 'WEB'], ['id' => 70, 'name' => 'TRANSITO ALEGRA'],
        ]));
        $this->mock(SiigoClient::class, function ($mock) {
            $sales = [
                '2026-12-14' => [[3, 'NOA-NEGRO-BERT-PL-37', 6], [3, 'NOA-NEGRO-BERT-PL-38', 2], [3, 'SOL-ORO-MIKI-ST-37', 3], [24, 'SOL-ORO-MIKI-ST-37', 5], [3, 'BOLSA', 9]],
                '2026-12-12' => [[3, 'SOL-ORO-MIKI-ST-37', 1, 'nc'], [31, 'NOA-NEGRO-BERT-PL-37', 50]],
            ];
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(fn ($endpoint, $query) => collect($sales[$query['created_start']] ?? [])
                ->filter(fn ($sale) => str_contains($endpoint, 'credit') === (($sale[3] ?? null) === 'nc'))
                ->map(fn ($sale) => [
                    'total' => 100,
                    'cost_center' => 1000 + $sale[0],
                    'date' => $query['created_start'],
                    'metadata' => ['created' => "{$query['created_start']}T10:00:00.12"],
                    'items' => [['code' => $sale[1], 'description' => $sale[1], 'quantity' => $sale[2], 'warehouse' => ['id' => $sale[0]], 'total' => 100]],
                ])->values()->all());
        });
        $this->catalog(['NOA-NEGRO-BERT-PL-37' => 'PLANA', 'NOA-NEGRO-BERT-PL-38' => 'PLANA', 'SOL-ORO-MIKI-ST-37' => 'STILETTO', 'LUZ-ORO-MIKI-BO-37' => 'BOLSO']);
        $this->stock([
            [3, 'NOA-NEGRO-BERT-PL-37', 10], [3, 'SOL-ORO-MIKI-ST-37', 50], [3, 'LUZ-ORO-MIKI-BO-37', 40], [3, 'BOLSA', 500],
            [24, 'SOL-ORO-MIKI-ST-37', 20], [70, 'NOA-NEGRO-BERT-PL-37', 300],
        ]);
    }

    /** @param array<string,string> $models código de producto => modelo, como los guarda el catálogo de la noche */
    private function catalog(array $models): void
    {
        cache()->forever(SiigoProductsCache::META_KEY, ['pages' => 1, 'total' => count($models)]);
        cache()->forever(SiigoProductsCache::PAGE_PREFIX . 1, array_map(fn ($code, $model) => ['code' => $code, 'description' => $code, 'model' => $model], array_keys($models), $models));
    }

    /** null = Siigo caído. La ruta conserva el controlador entre peticiones, así que el simulado lee siempre lo último puesto aquí. */
    private function stock(?array $rows): void
    {
        $first = !isset($this->rows);
        $this->rows = [$rows];

        if ($first) {
            $this->mock(SiigoReportService::class, fn ($mock) => $mock->shouldReceive('table')->andReturnUsing(fn () => array_map(fn ($row) => [
                'Code' => $row[1], 'productwarehousecode' => $row[0], 'Description' => $row[1], 'QuantityBalance' => $row[2],
            ], $this->rows[0] ?? throw new \Exception('Siigo caído'))));
        }
    }

    private function url(string $query): string
    {
        return URL::temporarySignedRoute('siigo.sales_inventory_data', now()->addDay()) . '&' . $query;
    }

    public function test_reparte_el_inventario_de_la_tienda_segun_lo_que_vende(): void
    {
        $data = $this->getJson($this->url('days=7&store=3'))->assertOk()->json();
        $categories = collect($data['categories'])->keyBy('code');

        // Alegra vendió 10 netas (6 + 2 planas, 3 - 1 stilettos) y tiene 100: las bolsas y lo que va en tránsito no cuentan
        $this->assertSame([100, 10], [$data['total']['stock'], $data['total']['sold']]);
        $this->assertSame([10, 80, -70], [$categories['Plana']['stock'], $categories['Plana']['target'], $categories['Plana']['difference']]);
        $this->assertSame([50, 20, 30], [$categories['Stiletto']['stock'], $categories['Stiletto']['target'], $categories['Stiletto']['difference']]);
        // Lo que no se vende no debería tener unidades
        $this->assertSame([40, 0, null], [$categories['Bolso']['stock'], $categories['Bolso']['target'], $categories['Bolso']['coverage']]);
        $this->assertSame(['37' => 60, '38' => 20], collect($categories['Plana']['sizes'])->pluck('target', 'size')->all());
        $this->assertSame(70, $data['total']['missing']);
        $this->assertSame(100, array_sum(array_column($data['categories'], 'target')));
    }

    public function test_la_categoria_es_el_modelo_del_producto_en_siigo_y_no_el_codigo(): void
    {
        // Dos productos del mismo tipo con distinto modelo, y uno creado hoy que aún no está en el catálogo
        $this->stock([[3, 'A-NEGRO-BERT-ZZ-37', 1], [3, 'B-NEGRO-BERT-ZZ-37', 2], [3, 'C-NEGRO-BERT-ZZ-37', 4], [3, 'NUEVO-NEGRO-BERT-ZZ-37', 8], [3, 'NUEVO-NEGRO-BERT-QQ-37', 16]]);
        $this->catalog(['A-NEGRO-BERT-ZZ-37' => 'TACON-NEU', 'B-NEGRO-BERT-ZZ-37' => ' tacon  neu ', 'C-NEGRO-BERT-ZZ-37' => 'BOLICHERO']);

        $stock = collect($this->getJson($this->url('days=7'))->assertOk()->json('categories'))->pluck('stock', 'name');

        $this->assertSame([11, 4, 16], [$stock['Tacon neu'], $stock['Bolichero'], $stock['Qq']]);
    }

    public function test_todas_las_tiendas_sin_la_bodega_web(): void
    {
        $data = $this->getJson($this->url('days=7'))->assertOk()->json();

        $this->assertSame([120, 15], [$data['total']['stock'], $data['total']['sold']]);
        $this->assertSame([3, 24], array_column($data['stores'], 'id'));
        $this->assertSame([20, 20], [$data['stores'][1]['categories']['Stiletto']['stock'], $data['stores'][1]['categories']['Stiletto']['target']]);
    }

    public function test_abre_con_lo_guardado_y_solo_consulta_siigo_al_actualizar(): void
    {
        $this->assertTrue($this->getJson($this->url('days=7'))->assertOk()->json('fresh'));
        $this->travel(20)->minutes();
        $this->stock([[3, 'NOA-NEGRO-BERT-PL-37', 7]]);

        $saved = $this->getJson($this->url('days=7'))->assertOk()->json();
        $this->assertSame([false, 120], [$saved['fresh'], $saved['total']['stock']]);

        $updated = $this->getJson($this->url('days=7&refresh=1'))->assertOk()->json();
        $this->assertSame([true, 7], [$updated['fresh'], $updated['total']['stock']]);
    }

    public function test_con_siigo_caido_muestra_el_ultimo_inventario_y_sin_uno_guardado_avisa(): void
    {
        $this->getJson($this->url('days=7'))->assertOk();
        $this->travel(20)->minutes();
        $this->stock(null);

        $data = $this->getJson($this->url('days=7&refresh=1'))->assertOk()->json();
        $this->assertTrue($data['stock_stale']);
        $this->assertSame('2026-12-14 15:00:00', $data['stock_updated_at']);

        cache()->store('array')->flush();
        $this->getJson($this->url('days=7'))->assertStatus(503);
    }

    public function test_solo_entra_con_enlace_firmado_y_correo_autorizado(): void
    {
        Mail::fake();
        config(['siigo.access.sales_inventory' => ['si@revent.com.co']]);

        $this->get(route('siigo.sales_inventory'))->assertForbidden();
        $this->getJson(route('siigo.sales_inventory_data', ['days' => 7]))->assertForbidden();
        $this->get(URL::temporarySignedRoute('siigo.sales_inventory', now()->addDay()))->assertOk()->assertSee('Ventas contra inventario');
        $this->getJson($this->url('days=99'))->assertStatus(422);

        $this->post(route('siigo.sales_inventory_send_access_link'), ['email' => 'no@revent.com.co']);
        Mail::assertNothingOutgoing();
        $this->post(route('siigo.sales_inventory_send_access_link'), ['email' => 'si@revent.com.co']);
        Mail::assertSent(SalesInventoryAccessLinkMail::class, fn ($mail) => $mail->hasTo('si@revent.com.co'));
    }
}
