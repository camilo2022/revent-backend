<?php

namespace Tests\Feature\Integration;

use App\Services\Siigo\SiigoCatalogService;
use App\Services\Siigo\SiigoSalesCacheService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Personas que entran (AlterVision) en el tablero de cumplimiento. AlterVision y Siigo siempre simulados y las cachés en memoria. */
class SalesComplianceVisitorsTest extends TestCase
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
        $this->partialMock(SiigoSalesCacheService::class, fn ($mock) => $mock->shouldReceive('months')->andReturn([]));
    }

    public function test_el_tablero_de_cumplimiento_pide_las_visitas_aparte_y_solo_si_hay_usuario(): void
    {
        config(['services.altervision.username' => 'api', 'services.altervision.password' => 'x']);
        Http::fake([
            'alter.test/api/getStores' => Http::response([['id' => 1, 'alias_id' => '197', 'name' => 'Revent Parque X'], ['id' => 2, 'alias_id' => '491', 'name' => 'Cámara apagada']]),
            'alter.test/api/v2/countAdjusted*eventType=11' => Http::response(['2026-12-13' => ['197' => 20, '491' => 0]]),
            'alter.test/api/v2/countAdjusted*' => Http::response(['2026-12-13' => ['197' => 30, '491' => 0]]),
        ]);
        $url = URL::temporarySignedRoute('siigo.sales_compliance_visitors', now()->addDay()) . '&date=2026-12-13';

        $this->getJson($url)->assertOk()->assertExactJson(['date' => '2026-12-13', 'stores' => ['3' => ['people' => 30, 'groups' => 20]]]);
        $this->getJson(route('siigo.sales_compliance_visitors', ['date' => '2026-12-13']))->assertForbidden();

        $board = URL::temporarySignedRoute('siigo.sales_compliance', now()->addDay());
        $this->get($board)->assertOk()->assertSee('sales_compliance/visitors');
        config(['services.altervision.username' => null]);
        $this->get($board)->assertOk()->assertDontSee('sales_compliance/visitors');
    }
}
