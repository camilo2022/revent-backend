<?php

namespace Tests\Feature\Integration;

use App\Mail\ConversionAccessLinkMail;
use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Conversión por hora. AlterVision y Siigo siempre simulados y las cachés en memoria. */
class ConversionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array', 'siigo.sales_compliance.sales_store' => 'array', 'services.altervision.url' => 'https://alter.test']);
        $this->travelTo('2026-12-14 15:00:00');
        Http::preventStrayRequests();
        $this->mock(SiigoCatalogService::class, fn ($mock) => $mock->shouldReceive('warehouses')->andReturn([
            ['id' => 3, 'name' => 'ALEGRA'], ['id' => 59, 'name' => 'NUESTRO ATLANTICO'], ['id' => 51, 'name' => 'UNICO CALI'],
        ]));
        $this->partialMock(SiigoSalesCacheService::class, fn ($mock) => $mock->shouldReceive('months')->andReturn([])->getMock()->shouldReceive('day')->andReturn(['movements' => [
            ['10:05', 3, 100.0, 1, 1, null, 1, 0.0, 7], ['10:50', 3, 100.0, 1, 1, null, 1, 0.0, 7], ['11:10', 3, 100.0, 1, 1, null, 1, 0.0, 8],
            ['11:20', 3, -100.0, 0, 1, null, -1, 0.0, 8], ['10:00', 51, 100.0, 1, 1, null, 1, 0.0, 9],
        ]]));
    }

    private function url(string $date): string
    {
        return URL::temporarySignedRoute('siigo.conversion_data', now()->addDay()) . "&date={$date}";
    }

    public function test_cruza_facturas_y_visitas_por_hora_y_tienda(): void
    {
        Http::fake([
            'alter.test/api/getStores' => Http::response([['id' => 1, 'alias_id' => 'A1', 'name' => 'Revent Alegra'], ['id' => 2, 'alias_id' => 'A2', 'name' => 'Revent Nuestro Atlántico'], ['id' => 3, 'alias_id' => 'A3', 'name' => 'Oficina']]),
            'alter.test/api/v2/countAdjusted*' => Http::response(['2026-12-13-10h' => ['A1' => 20], '2026-12-13-11h' => ['A1' => 10], '2026-12-13-12h' => ['A2' => 5, 'A3' => 99]]),
        ]);

        $data = $this->getJson($this->url('2026-12-13'))->assertOk()->json();
        $stores = collect($data['stores'])->keyBy('id');

        $this->assertEquals(['visitors' => 20, 'invoices' => 2, 'conversion' => 10], $stores[3]['hours'][10]);
        $this->assertEquals([30, 3, 10], [$stores[3]['visitors'], $stores[3]['invoices'], $stores[3]['conversion']]);
        $this->assertEquals([5, 0, 0], [$stores[59]['visitors'], $stores[59]['invoices'], $stores[59]['conversion']]);
        // Único Cali vendió pero no tiene contador: no infla la conversión del total
        $this->assertEquals([35, 3], [$data['total']['visitors'], $data['total']['invoices']]);
        $this->assertSame([['UNICO CALI'], ['Oficina']], [$data['without_counter'], $data['unmatched']]);
    }

    public function test_avisa_si_altervision_no_acepta_el_usuario(): void
    {
        Http::fake(['alter.test/*' => Http::response('"Invalid username or password"', 401)]);

        $this->getJson($this->url('2026-12-13'))->assertStatus(503)->assertJsonPath('message', fn ($message) => str_contains($message, 'no aceptó el usuario'));
    }

    public function test_solo_entra_con_enlace_firmado_y_correo_autorizado(): void
    {
        Mail::fake();
        config(['siigo.access.conversion' => ['si@revent.com.co']]);

        $this->get(route('siigo.conversion'))->assertForbidden();
        $this->getJson(route('siigo.conversion_data', ['date' => '2026-12-13']))->assertForbidden();
        $this->get(URL::temporarySignedRoute('siigo.conversion', now()->addDay()))->assertOk()->assertSee('Conversión por hora');
        $this->getJson($this->url('2026-12-15'))->assertStatus(422);
        $this->get(route('siigo.conversion_access'))->assertOk();

        $this->post(route('siigo.conversion_send_access_link'), ['email' => 'no@revent.com.co']);
        Mail::assertNothingOutgoing();
        $this->post(route('siigo.conversion_send_access_link'), ['email' => 'si@revent.com.co']);
        Mail::assertSent(ConversionAccessLinkMail::class, fn ($mail) => $mail->hasTo('si@revent.com.co'));
    }
}
