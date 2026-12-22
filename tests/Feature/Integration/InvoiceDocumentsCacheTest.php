<?php

namespace Tests\Feature\Integration;

use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoInvoiceDocumentsCache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Facturas guardadas para el reporte de facturación: Siigo simulado, disco falso. */
class InvoiceDocumentsCacheTest extends TestCase
{
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-21 10:00:00');

        $this->mock(SiigoClient::class, function ($mock) {
            $mock->shouldReceive('token')->andReturn('token');
            $mock->shouldReceive('paginate')->andReturnUsing(function ($endpoint, $query) {
                $this->asked[] = [$endpoint, $query['created_start']];
                $date = $query['created_start'];

                return [
                    [
                        'id' => "{$endpoint}-{$date}-a", 'name' => "FV-1-{$date}", 'prefix' => 'FV', 'number' => 1, 'date' => $date,
                        'cost_center' => 197, 'seller' => 5, 'total' => 100, 'public_url' => 'https://x',
                        'customer' => ['identification' => '123', 'name' => ['Ana']],
                        'metadata' => ['created' => "{$date}T08:00:00.1"],
                        'payments' => [['id' => 1, 'name' => 'Efectivo', 'value' => 100]],
                        'items' => [['code' => 'A1', 'description' => 'X', 'quantity' => 1, 'price' => 84, 'total' => 100, 'taxes' => [['id' => 1, 'name' => 'IVA', 'value' => 16]], 'discount' => ['percentage' => 5, 'value' => 4], 'warehouse' => ['id' => 3, 'name' => 'ALEGRA']]],
                    ],
                    // Siigo devuelve también lo del día siguiente a las 00:00: no es de este día
                    ['id' => 'next', 'metadata' => ['created' => date('Y-m-d', strtotime($date . ' +1 day')) . 'T00:00:00.0'], 'items' => []],
                ];
            });
        });
    }

    public function test_los_dias_cerrados_se_guardan_y_la_segunda_vez_no_se_consulta_siigo(): void
    {
        config(['siigo.invoices.recent_days' => 0]);
        $cache = app(SiigoInvoiceDocumentsCache::class);

        $first = $cache->documents('invoices', '2026-12-19 00:00:00', '2026-12-21 23:59:59', 'token');
        $this->assertCount(3, $first);
        $this->assertCount(3, $this->asked);
        // Del cliente no se guarda nada
        $this->assertArrayNotHasKey('customer', $first[0]);
        $this->assertSame(16, $first[0]['items'][0]['taxes'][0]['value']);
        // El 360 suma el descuento de cada producto
        $this->assertSame(4, $first[0]['items'][0]['discount']['value']);

        $this->asked = [];
        $counts = [];
        $second = $cache->documents('invoices', '2026-12-19 00:00:00', '2026-12-21 23:59:59', 'token', false, $counts);

        $this->assertEquals($first, $second);
        // Solo hoy se vuelve a consultar
        $this->assertSame([['/v1/invoices', '2026-12-21']], array_map(fn ($a) => [$a[0], $a[1]], $this->asked));
        $this->assertSame(['from_cache' => 2, 'from_siigo' => 1], $counts);
    }

    public function test_volver_a_consultar_trae_todo_de_siigo_y_el_rango_respeta_la_hora(): void
    {
        config(['siigo.invoices.recent_days' => 0]);
        $cache = app(SiigoInvoiceDocumentsCache::class);
        $cache->documents('invoices', '2026-12-19 00:00:00', '2026-12-20 23:59:59', 'token');
        $this->asked = [];

        $documents = $cache->documents('invoices', '2026-12-19 09:00:00', '2026-12-20 23:59:59', 'token', true);

        $this->assertCount(2, $this->asked);
        // Lo del 19 se creó a las 8: queda fuera de un rango que empieza a las 9
        $this->assertSame(['FV-1-2026-12-20'], array_column($documents, 'name'));
    }

    public function test_el_estado_dice_que_dias_faltan(): void
    {
        config(['siigo.invoices.recent_days' => 0]);
        $cache = app(SiigoInvoiceDocumentsCache::class);
        $cache->documents('invoices', '2026-12-19 00:00:00', '2026-12-19 23:59:59', 'token');
        $cache->documents('credit_notes', '2026-12-19 00:00:00', '2026-12-20 23:59:59', 'token');

        $status = $this->getJson(route('siigo.export_invoice_cache_status', ['month' => '2026-12']))->assertOk()->json();

        // Solo cuenta hasta hoy; el 20 tiene notas crédito pero no facturas
        $this->assertSame(21, $status['days']);
        $this->assertSame(1, $status['cached']);
        $this->assertContains('2026-12-20', $status['missing']);
        $this->assertTrue($status['includes_today']);
        $this->assertNull($status['catalogs']['purchases']);
    }

    public function test_las_compras_y_productos_se_reutilizan_unas_horas(): void
    {
        $cache = app(SiigoInvoiceDocumentsCache::class);
        $calls = 0;
        $fetch = function () use (&$calls) { $calls++; return ['A1' => ['model' => 'M']]; };

        $cache->catalog('products', $fetch);
        $cache->catalog('products', $fetch);
        $this->assertSame(1, $calls);

        $cache->catalog('products', $fetch, true);
        $this->assertSame(2, $calls);

        $this->travel(25)->hours();
        $this->assertSame(['A1' => ['model' => 'M']], $cache->catalog('products', $fetch));
        $this->assertSame(3, $calls);
    }

    public function test_el_formulario_acepta_volver_a_consultar(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $this->post(route('siigo.export_invoice_download'), ['month' => '2026-11', 'refresh' => '1'])->assertOk();

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ExportInvoiceSiigoJob::class, fn ($job) => $job->filters['refresh'] === true);
    }

    public function test_los_ultimos_dias_siempre_se_vuelven_a_consultar(): void
    {
        $cache = app(SiigoInvoiceDocumentsCache::class);
        $cache->documents('invoices', '2026-12-10 00:00:00', '2026-12-21 23:59:59', 'token');
        $this->asked = [];

        $cache->documents('invoices', '2026-12-10 00:00:00', '2026-12-21 23:59:59', 'token');

        // Del 18 al 21: los tres días cerrados más recientes y hoy
        $this->assertSame(['2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21'], array_column($this->asked, 1));
    }

    public function test_un_archivo_dañado_se_vuelve_a_consultar(): void
    {
        config(['siigo.invoices.recent_days' => 0]);
        Storage::disk('local')->put('siigo/facturas/invoices/2026-12/2026-12-10.json.gz', 'no es gzip');

        $documents = app(SiigoInvoiceDocumentsCache::class)->documents('invoices', '2026-12-10 00:00:00', '2026-12-10 23:59:59', 'token');

        $this->assertCount(1, $documents);
        $this->assertCount(1, $this->asked);
    }

    public function test_el_estado_no_acepta_periodos_enormes(): void
    {
        $this->getJson(route('siigo.export_invoice_cache_status', ['created_start' => '1900-01-01', 'created_end' => '2026-12-01']))
            ->assertStatus(422);
    }

    public function test_el_envio_programado_trae_compras_al_dia_y_el_dia_1_consulta_todo_el_mes(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $this->artisan('siigo:export-invoice-scheduled');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ExportInvoiceSiigoJob::class, fn ($job) => $job->filters['refresh_catalogs'] === true && $job->filters['refresh'] === false);

        $this->travelTo('2027-01-01 06:15:00');
        $this->artisan('siigo:export-invoice-scheduled');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\ExportInvoiceSiigoJob::class, fn ($job) => $job->filters['refresh'] === true && $job->filters['created_start'] === '2026-12-01 00:00:00');
    }

    public function test_el_comando_guarda_el_mes_para_el_reporte(): void
    {
        $this->artisan('siigo:cache-invoices', ['month' => '2026-11'])->assertSuccessful();

        $status = app(SiigoInvoiceDocumentsCache::class)->status('2026-11-01 00:00:00', '2026-11-30 23:59:59');
        $this->assertSame(30, $status['cached']);
    }
}
