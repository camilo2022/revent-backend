<?php

namespace Tests\Feature\Integration;

use App\Mail\PendingTransfersAccessLinkMail;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Sleep;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Traslados por recepcionar. Siigo siempre simulado y las cachés en memoria. */
class PendingTransfersTest extends TestCase
{
    /** [bodega => filas de movimientos] */
    private array $movements = [];

    /** [id => [observación, origen]] */
    private array $documents = [];

    private bool $down = false;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'siigo.sales_compliance.sales_store' => 'array']);
        $this->travelTo('2026-12-14 15:00:00');

        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'], ['id' => 70, 'name' => 'TRANSITO ALEGRA'],
        ]));
        $this->partialMock(SiigoClient::class, fn ($mock) => $mock->shouldReceive('token')->andReturn('token'));

        Http::fake(function ($request) {
            if ($this->down) {
                return Http::response('sin servicio', 503);
            }

            if ($request->method() === 'POST') {
                $warehouse = collect(json_decode($request['FilterCriterias'], true))->firstWhere('Field', 'WarehouseFilter')['Value'][0];

                return Http::response(['data' => ['Value' => ['Table' => $this->movements[$warehouse] ?? []]]]);
            }

            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            if (isset($query['id'])) {
                return Http::response(['DocName' => 'NT', 'CreatedByUser' => 'Revent  Alegra DOS ']);
            }

            [$observation, $origin, $destination] = ($this->documents[$query['ACEntryID']] ?? ['', 'TRANSITO ALEGRA']) + [2 => 'ALEGRA'];

            return Http::response(['response' => '<table class="TableDocumentDetail"><tbody><tr><td>1</td><td>A37</td><td>A</td><td></td><td>' . $origin . '</td><td>' . $destination . '</td><td>1.00</td></tr></tbody></table>'
                . '<table><tr><td><strong>Observaciones: </strong><br /></td></tr><tr><td style="x">' . $observation . '</td></tr></table>']);
        });
    }

    private function row(string $note, string $date, string $code, int $in, int $out, ?int $initial = null): array
    {
        return [
            'ProductCode' => $code, 'ProductName' => "NOA-NEGRO-BERT-PL-" . substr($code, 1), 'Voucher' => $note, 'VoucherID' => (int) preg_replace('/\D/', '', $note),
            'ElaborationDate' => "{$date}T00:00:00", 'EntryQuantity' => $in, 'OutputQuantity' => $out, 'InitialQuantityHidden' => $initial,
        ];
    }

    private function board(string $extra = ''): array
    {
        return $this->getJson(URL::temporarySignedRoute('siigo.pending_transfers_data', now()->addDay()) . $extra)->assertOk()->json();
    }

    public function test_asocia_las_recepciones_por_la_observacion_y_solo_deja_lo_pendiente(): void
    {
        $this->movements[70] = [
            $this->row('NT-10', '2026-12-01', 'A37', 5, 0, 0), $this->row('NT-10', '2026-12-01', 'A38', 4, 0, 0),
            $this->row('NT-11', '2026-12-12', 'A37', 5, 0),
            $this->row('NT-12', '2026-12-12', 'A39', 2, 0, 0),
            // NT-20 recibe la segunda nota, aunque la primera sea más antigua; NT-21 recibe una parte de la primera
            $this->row('NT-20', '2026-12-13', 'A37', 0, 5), $this->row('NT-21', '2026-12-13', 'A37', 0, 3),
            $this->row('NT-22', '2026-12-13', 'A39', 0, 2),
        ];
        $this->documents = [10 => ['PEDIDO<br/>DE ELI', 'REVENT'], 20 => ['APROBACION DE TRASLADO DE TRANSITO: NT-11'], 21 => ['APROBACION DE TRASLADO DE TRANSITO: NT-10'], 22 => ['APROBACION DE TRASLADO DE TRANSITO: NT-12']];
        $this->documents = array_map(fn ($document) => $document + [1 => 'TRANSITO ALEGRA'], $this->documents);

        $data = $this->board();

        $this->assertSame(['NT-10'], array_column($data['transfers'], 'voucher'));
        $note = $data['transfers'][0];
        $this->assertSame([9, 3, 6], [$note['sent'], $note['received'], $note['pending']]);
        $this->assertSame(['REVENT', 'ALEGRA', "PEDIDO\nDE ELI", 'Revent Alegra DOS', 13, 'red'], [$note['origin'], $note['destination'], $note['observation'], $note['user'], $note['days'], $note['age']]);
        $this->assertSame([['NT-21', 3, false]], array_map(fn ($r) => [$r['voucher'], $r['quantity'], $r['estimated']], $note['receptions']));
        $this->assertSame([2, 4], array_column($note['items'], 'pending'));
    }

    public function test_lo_recibido_en_siigo_sin_observacion_se_asocia_por_producto_y_se_marca(): void
    {
        $this->movements[70] = [
            $this->row('NT-10', '2026-12-01', 'A37', 2, 0, 0),
            $this->row('NT-11', '2026-12-02', 'A37', 2, 0), $this->row('NT-11', '2026-12-02', 'A38', 6, 0, 0),
            // Se parece más a NT-11 que a la más antigua
            $this->row('NT-20', '2026-12-03', 'A37', 0, 2), $this->row('NT-20', '2026-12-03', 'A38', 0, 5),
        ];

        $transfers = collect($this->board()['transfers'])->keyBy('voucher');

        $this->assertSame([2, []], [$transfers['NT-10']['pending'], $transfers['NT-10']['receptions']]);
        $this->assertSame([7, 1], [$transfers['NT-11']['received'], $transfers['NT-11']['pending']]);
        $this->assertTrue($transfers['NT-11']['receptions'][0]['estimated']);
    }

    public function test_lo_que_sale_de_transito_hacia_otra_bodega_no_cuenta_como_recibido(): void
    {
        $this->movements[70] = [
            $this->row('NT-10', '2026-12-01', 'A37', 5, 0, 0),
            $this->row('NT-20', '2026-12-03', 'A37', 0, 2), $this->row('NT-21', '2026-12-04', 'A37', 0, 1),
        ];
        // NT-20 entra a la bodega final (Alegra); NT-21 se fue para Portal
        $this->documents = [21 => ['', 'TRANSITO ALEGRA', 'PORTAL']];

        $note = $this->board()['transfers'][0];

        $this->assertSame([5, 2, 2], [$note['sent'], $note['received'], $note['pending']]);
        $this->assertSame([['NT-20', 2, null], ['NT-21', 1, 'PORTAL']], array_map(fn ($r) => [$r['voucher'], $r['quantity'], $r['elsewhere']], $note['receptions']));
        $this->assertSame([2, 2], [$note['items'][0]['received'], $note['items'][0]['pending']]);
    }

    public function test_el_saldo_anterior_no_se_carga_a_las_notas_del_periodo(): void
    {
        $this->movements[70] = [
            // Había 4 de antes; salieron 3 aprobando una nota vieja y queda 1 más las 5 de la nota nueva
            $this->row('NT-20', '2026-11-20', 'A37', 0, 3, 4), $this->row('NT-10', '2026-12-13', 'A37', 5, 0),
        ];
        $this->documents = [20 => ['APROBACION DE TRASLADO DE TRANSITO: NT-1', 'TRANSITO ALEGRA']];

        $data = $this->board();

        $this->assertSame([5, 0, 'green'], [$data['transfers'][0]['pending'], $data['transfers'][0]['received'], $data['transfers'][0]['age']]);
        $this->assertSame(1, $data['older_units']);
    }

    public function test_abre_con_lo_guardado_y_con_siigo_caido_lo_conserva(): void
    {
        Sleep::fake();
        $this->movements[70] = [$this->row('NT-10', '2026-12-13', 'A37', 5, 0, 0)];
        $this->assertTrue($this->board()['fresh']);

        $this->travel(20)->minutes();
        $this->movements[70][] = $this->row('NT-11', '2026-12-14', 'A38', 1, 0, 0);
        $this->assertSame([false, 1], [($saved = $this->board())['fresh'], count($saved['transfers'])]);
        $this->assertSame([true, 2], [($new = $this->board('&refresh=1'))['fresh'], count($new['transfers'])]);

        $this->travel(20)->minutes();
        $this->down = true;
        $this->assertSame([true, 2], [($old = $this->board('&refresh=1'))['error'], count($old['transfers'])]);
    }

    public function test_solo_entra_con_enlace_firmado_y_correo_autorizado(): void
    {
        Mail::fake();
        config(['siigo.access.pending_transfers' => ['si@revent.com.co']]);

        $this->get(route('siigo.pending_transfers'))->assertForbidden();
        $this->getJson(route('siigo.pending_transfers_data'))->assertForbidden();
        $this->get(URL::temporarySignedRoute('siigo.pending_transfers', now()->addDay()))->assertOk()->assertSee('Traslados por recepcionar');
        $this->get(route('siigo.transfer_approval'))->assertOk()->assertSee('Recepción de traslados');

        $this->post(route('siigo.pending_transfers_send_access_link'), ['email' => 'no@revent.com.co']);
        Mail::assertNothingOutgoing();
        $this->post(route('siigo.pending_transfers_send_access_link'), ['email' => 'si@revent.com.co']);
        Mail::assertSent(PendingTransfersAccessLinkMail::class, fn ($mail) => $mail->hasTo('si@revent.com.co'));
    }
}
