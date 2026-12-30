<?php

namespace Tests\Feature\Integration;

use App\Exports\InventorySiigoExport;
use App\Jobs\ExportInventorySiigoJob;
use App\Jobs\ExportPurchaseSiigoJob;
use App\Services\Siigo\SiigoAuth;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoExportDataService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** Descarga en paralelo de los reportes de inventario y compras. Siigo siempre simulado. */
class SiigoExportDataTest extends TestCase
{
    private function fakePages(array $items, ?int $failOnce = null): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($items, &$failOnce) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            if ((int) $query['page'] === $failOnce) {
                $failOnce = null;

                return Http::response('ocupado', 500);
            }

            return Http::response([
                'pagination' => ['total_results' => count($items)],
                'results' => array_slice($items, ($query['page'] - 1) * 100, 100),
            ]);
        });
    }

    public function test_inventario_trae_todas_las_paginas_en_orden_y_los_dos_archivos_usan_una_descarga(): void
    {
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->partialMock(SiigoClient::class, fn ($mock) => $mock->shouldReceive('token')->andReturn('token'));
        // La página 5 falla la primera vez
        $this->fakePages(array_map(fn ($i) => [
            'id' => "id{$i}", 'code' => "P{$i}", 'name' => "NOA-NEGRO-BERT-PL-{$i}", 'account_group' => ['id' => 1, 'name' => 'Calzado'],
            'additional_fields' => ['model' => 'PLANA'], 'warehouses' => [['id' => 3, 'name' => 'ALEGRA', 'quantity' => $i % 3 - 1], ['id' => 4, 'name' => 'OTRA', 'quantity' => 0]],
        ], range(1, 1050)), 5);

        foreach ([[true, 2], [false, 3]] as [$positive, $first]) {
            $data = app(SiigoExportDataService::class)->inventory(['type' => 'Product', 'page_size' => 100, 'positive' => $positive]);
            $requests ??= count(Http::recorded());
            $rows = iterator_to_array((new InventorySiigoExport('x', ['P2' => [3 => ['first_date' => '2026-01-02', 'second_date' => '2026-01-05']]], [], ['positive' => $positive], [], $data['products']))->generator(), false);

            $this->assertSame(array_map(fn ($i) => "P{$i}", range($first, 1050, 3)), array_column($rows, 'CODIGO'));
            $this->assertSame($positive ? ['2026-01-02', '2026-01-05', 3] : [null, null, null], array_values(array_intersect_key($rows[0], array_flip(['FECHA', 'SEGUNDA_FECHA', 'DIFERENCIA']))));
        }

        $this->assertCount($requests, Http::recorded());
    }

    public function test_los_jobs_arman_el_excel_y_lo_envian(): void
    {
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->travelTo('2026-12-29 12:00:00');
        $this->partialMock(SiigoClient::class, fn ($mock) => $mock->shouldReceive('token')->andReturn('token'));
        $this->mock(SiigoAuth::class, fn ($mock) => $mock->shouldReceive('token')->andReturn('token'));
        Http::preventStrayRequests();
        Http::fake([
            '*/v1/products*' => Http::response(['pagination' => ['total_results' => 1], 'results' => [['id' => 'a', 'code' => 'P1', 'name' => 'NOA-NEGRO-BERT-PL-37', 'additional_fields' => ['model' => 'PLANA'], 'warehouses' => [['id' => 3, 'name' => 'ALEGRA', 'quantity' => 4]]]]]),
            '*/v1/purchases*' => Http::response(['pagination' => ['total_results' => 1], 'results' => [['id' => 'c', 'date' => '2026-12-05', 'name' => 'FC-1', 'cost_center' => 9, 'metadata' => ['created' => '2026-12-05'], 'items' => [['code' => 'P1', 'description' => 'NOA-NEGRO-BERT-PL-37', 'quantity' => 4, 'price' => 10, 'total' => 40, 'warehouse' => ['id' => 3, 'name' => 'ALEGRA']]]]]]),
            '*/v1/warehouses' => Http::response([['id' => 3, 'name' => 'ALEGRA']]),
            '*/v1/cost-centers' => Http::response([['id' => 9, 'name' => 'COMPRAS']]),
        ]);
        $sheets = [];
        Mail::shouldReceive('to')->andReturn(new class($sheets) {
            public function __construct(public array &$sheets) {}

            public function send($mail): void
            {
                $this->sheets[] = IOFactory::load($mail->attachmentPath)->getActiveSheet()->toArray(null, false, false);
            }
        });

        (new ExportInventorySiigoJob(['type' => 'Product', 'page_size' => 100, 'positive' => true], 'a@revent.com.co'))->handle();
        (new ExportPurchaseSiigoJob(['created_start' => '2026-12-01 00:00:00', 'created_end' => '2026-12-31 23:59:59'], 'a@revent.com.co'))->handle();

        [$inventory, $purchases] = array_map(fn ($rows) => array_combine($rows[0], $rows[1]), $sheets);
        $this->assertSame(['P1', 'PLANA', 'G2 - ALEGRA', 4, '2026-12-05'], [$inventory['CODIGO'], $inventory['MODELO'], $inventory['BODEGA'], $inventory['CANTIDAD'], $inventory['FECHA']]);
        $this->assertSame(['FC-1', 'COMPRAS', 'PLANA', 'G2 - ALEGRA', 40], [$purchases['DOCUMENTO'], $purchases['CENTRO DE COSTO'], $purchases['MODELO'], $purchases['BODEGA'], $purchases['TOTAL']]);
    }

    public function test_de_las_compras_lee_solo_hasta_un_mes_antes_del_rango(): void
    {
        // Una compra por hora, de la más nueva a la más vieja
        $this->travelTo('2026-12-29 12:00:00');
        $this->fakePages(array_map(fn ($i) => [
            'id' => "c{$i}", 'date' => now()->subHours($i)->toDateString(), 'metadata' => ['created' => now()->subHours($i)->format('Y-m-d\TH:i:s')], 'items' => [],
        ], range(0, 4999)));

        $purchases = app(SiigoExportDataService::class)->purchases('token', '2026-12-01 00:00:00', '2026-12-31 23:59:59');

        $this->assertCount(28 * 24 + 13, $purchases);
        $this->assertLessThan(20, count(Http::recorded()));
    }
}
