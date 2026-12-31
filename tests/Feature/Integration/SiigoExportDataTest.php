<?php

namespace Tests\Feature\Integration;

use App\Exports\InventorySiigoExport;
use App\Jobs\ExportInventorySiigoJob;
use App\Jobs\ExportInvoice360SiigoJob;
use App\Jobs\ExportInvoiceSiigoJob;
use App\Jobs\ExportPurchaseSiigoJob;
use App\Services\Siigo\SiigoAuth;
use App\Services\Siigo\SiigoClient;
use App\Services\Siigo\SiigoExportDataService;
use App\Services\Siigo\SiigoSalesDocumentsService;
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

    public function test_facturas_360_y_compras_usan_una_sola_descarga_de_productos(): void
    {
        config(['cache.default' => 'array']);
        Storage::fake('local');
        $this->travelTo('2026-12-29 06:15:00');
        $this->partialMock(SiigoClient::class, fn ($mock) => $mock->shouldReceive('token')->andReturn('token'));
        Http::preventStrayRequests();
        $page = fn (array $results) => Http::response(['pagination' => ['total_results' => count($results), 'page_size' => 100], 'results' => $results]);
        $item = ['code' => 'P1', 'description' => 'NOA-NEGRO-BERT-PL-37', 'quantity' => 1, 'price' => 10, 'total' => 10, 'warehouse' => ['id' => 3, 'name' => 'ALEGRA']];
        $purchaseCode = 'P1';
        Http::fake([
            '*/v1/products*' => $page([['id' => 'a', 'code' => 'P1', 'additional_fields' => ['model' => 'PLANA']]]),
            '*/v1/purchases*' => function () use ($page, $item, &$purchaseCode) {
                return $page([['id' => 'c', 'date' => '2026-12-05', 'name' => 'FC-1', 'cost_center' => 9, 'metadata' => ['created' => '2026-12-05'], 'items' => [['code' => $purchaseCode, 'type' => 'Product'] + $item, ['code' => '52353001', 'type' => 'Account', 'description' => 'Energía', 'warehouse' => null] + $item]]]);
            },
            '*/v1/invoices*' => $page([['id' => 'f', 'name' => 'FV-1-1', 'prefix' => 'A', 'number' => 1, 'date' => '2026-12-28', 'cost_center' => 9, 'seller' => 7, 'total' => 10, 'metadata' => ['created' => '2026-12-28T10:00:00'], 'items' => [$item], 'payments' => []]]),
            '*/v1/credit-notes*' => $page([]),
            '*/v1/users*' => $page([['id' => 7, 'first_name' => 'ANA', 'last_name' => 'P']]),
            '*/v1/cost-centers' => Http::response([['id' => 9, 'name' => 'ALEGRA']]),
            '*' . config('siigo.endpoints.services.acreport') => Http::response(['data' => ['Value' => ['Table' => [['DocName' => 'FV-1-1', 'ACEntryID' => 5, 'DocDate' => '2026-12-28T10:05:00', 'FullName' => 'maria']]]]]),
        ]);
        $sheets = [];
        Mail::shouldReceive('to')->andReturn(new class($sheets) {
            public function __construct(public array &$sheets) {}

            public function send($mail): void
            {
                $this->sheets[] = array_map(fn ($sheet) => $sheet->toArray(null, false, false), IOFactory::load($mail->attachmentPath)->getAllSheets());
            }
        });
        $downloads = fn (string $path) => Http::recorded(fn ($request) => str_contains($request->url(), $path))->count();
        $filters = ['created_start' => '2026-12-28 00:00:00', 'created_end' => '2026-12-28 23:59:59', 'refresh' => false, 'refresh_catalogs' => true];

        (new ExportInvoiceSiigoJob($filters, 'a@revent.com.co'))->handle();
        (new ExportInvoice360SiigoJob($filters, 'a@revent.com.co'))->handle();
        $this->assertSame([1, 1], [$downloads('/v1/products'), $downloads('/v1/purchases')]);

        $month = ['created_start' => '2026-12-01 00:00:00', 'created_end' => '2026-12-31 23:59:59'];
        (new ExportPurchaseSiigoJob($month, 'a@revent.com.co'))->handle();
        $this->assertSame(1, $downloads('/v1/products'));

        // Un producto que no estaba en la descarga: se vuelve a consultar
        $purchaseCode = 'NUEVO';
        (new ExportPurchaseSiigoJob($month, 'a@revent.com.co'))->handle();
        $this->assertSame(2, $downloads('/v1/products'));

        // Al otro día, el primero de la mañana descarga de nuevo
        $this->travel(1)->days();
        (new ExportInvoiceSiigoJob($filters, 'a@revent.com.co'))->handle();
        $this->assertSame(3, $downloads('/v1/products'));

        [$detail] = $sheets[0];
        $row = array_combine($detail[0], $detail[1]);
        $this->assertSame(['PLANA', '2026-12-05'], [$row['MODELO'], collect($row)->first(fn ($value) => $value === '2026-12-05')]);
        $this->assertSame('MARIA', array_combine($sheets[1][0][0], $sheets[1][0][1])['CLIENTE']);
        $this->assertSame($detail, $sheets[1][1]);
    }

    public function test_los_clientes_del_360_se_piden_por_semanas_y_por_mitades_si_siigo_no_puede(): void
    {
        Http::preventStrayRequests();
        $ranges = [];
        Http::fake(['*' => function ($request) use (&$ranges) {
            $filter = json_decode(base64_decode(json_decode($request['Params'], true)['Filter']), true);
            [$from, $to] = collect($filter)->firstWhere('Field', 'DocDate')['Value'];
            $ranges[] = "{$from}-{$to}";

            return $from !== $to && $from === '20261208'
                ? Http::response('Muy grande', 500)
                : Http::response(['data' => ['Value' => ['Table' => [['DocName' => $from, 'ACEntryID' => 1, 'DocDate' => $from, 'FullName' => 'x']]]]]);
        }]);

        $documents = app(SiigoSalesDocumentsService::class)->between('token', '2026-12-01 00:00:00', '2026-12-16 23:59:59');

        $this->assertSame(['20261201-20261207', '20261208-20261214', '20261208-20261211', '20261208-20261209', '20261208-20261208', '20261209-20261209', '20261210-20261211', '20261212-20261214', '20261215-20261216'], $ranges);
        $this->assertCount(6, $documents);
    }

    public function test_los_reportes_de_la_manana_salen_en_fila_desde_las_seis(): void
    {
        $times = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->mapWithKeys(fn ($event) => [trim(strrchr($event->command, ' ')) => $event->expression])
            ->filter(fn ($time, $command) => str_starts_with($command, 'siigo:export-'));

        $this->assertSame([
            'siigo:export-invoice-scheduled' => '0 6 * * *',
            'siigo:export-invoice-360-scheduled' => '1 6 * * *',
            'siigo:export-purchase-scheduled' => '2 6 * * *',
            'siigo:export-inventory-scheduled' => '3 6 * * *',
        ], $times->all());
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
