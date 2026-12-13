<?php

namespace Tests\Feature\Integration;

use App\Jobs\SyncAccountsPayableSiigoJob;
use App\Models\User;
use App\Services\Siigo\AccountPayable\AccountPayableCopyService;
use App\Services\Siigo\AccountPayable\AccountPayableCopyStore;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Copia nocturna de cuentas por pagar: qué guarda, cuándo se usa y qué se bloquea con Siigo caído. Siigo va simulado. */
class AccountPayableCopyTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/integration/accounts_payable';

    private string $path;

    /** Siigo responde, está caído del todo, falla solo los reportes o entrega los documentos incompletos. */
    private string $siigo = 'ok';

    private int $saldo = 100;

    private int $calls = 0;

    private int $logins = 0;

    /** Inicios de sesión que Siigo rechaza por límite de solicitudes. */
    private int $limited = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = storage_path('framework/testing/accounts_payable_' . uniqid());
        config(['siigo.account_payable_copy.path' => $this->path]);

        Carbon::setTestNow('2026-12-10 04:00:00');
        Sleep::fake();
        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => $this->respond($request));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->path);
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function respond(Request $request)
    {
        $this->calls++;

        if ($this->siigo === 'caido') {
            throw new ConnectionException('cURL error 28: Operation timed out');
        }

        $url = $request->url();

        if (str_contains($url, '/auth')) {
            $this->logins++;

            if ($this->limited > 0) {
                $this->limited--;

                return Http::response('{"Status": 429, "Errors": [{"Code": "requests_limit","Message": "Rate limit is exceeded. Try again in 10 seconds."}]}', 429);
            }

            return Http::response(['access_token' => 'x']);
        }

        if ($this->siigo === 'sin_reportes') {
            return Http::response('Service Unavailable', 503);
        }

        if (str_contains($url, 'getreport')) {
            return $this->report($request->data());
        }

        return match (true) {
            str_contains($url, 'third-party/account') => Http::response(['AccountDto' => ['BasicData' => ['CompanyName' => 'Calzado Uno'], 'Comments' => 'PT']]),
            str_contains($url, 'GetById') => Http::response(['ERPDocumentTypeId' => 23202, 'DocClass' => 'RP', 'Code' => 1, 'Title' => 'Recibo de pago']),
            str_contains($url, 'GetActiveJournalEntryAutomaticEnumTypes') => Http::response([['ERPDocCode' => '21', 'ERPDocumentTypeID' => 21, 'ERPDocClass' => 'CC', 'Name' => 'Cruce']]),
            str_contains($url, 'Autocomplete') => Http::response([]),
            default => Http::response('', 404),
        };
    }

    private function report(array $body)
    {
        $rows = match ($body['Id']) {
            5438 => [
                ['AccountID' => 1, 'MsThirdPartyID' => 'uuid-1', 'FullName' => 'Proveedor uno', 'TotalBalance' => $this->saldo],
                ['AccountID' => 2, 'MsThirdPartyID' => 'uuid-2', 'FullName' => 'Proveedor dos', 'TotalBalance' => 50],
            ],
            5436 => [['DueName' => 'FC-1', 'Saldo' => $this->saldo]],
            5451 => str_contains($body['FilterCriterias'], '"Compra"') ? [] : [
                ['ACEntryID' => 9, 'AccountID' => 1, 'FullName' => 'Proveedor uno', 'DocDate' => '2026-12-02T00:00:00', 'TotalValue' => 30, 'TotalAdvance' => 5],
                ['ACEntryID' => 8, 'AccountID' => 2, 'FullName' => 'Proveedor dos', 'DocDate' => '2026-11-03T00:00:00', 'TotalValue' => 70, 'TotalAdvance' => 0],
            ],
        };

        // El total de Siigo a veces se pasa por unas filas: eso no es un error
        $total = $rows ? count($rows) + 1 : 0;

        if ($this->siigo === 'incompleto' && $body['Id'] === 5436) {
            $rows = [];
        }

        return Http::response(['totalCount' => $total, 'data' => ['Value' => ['Table' => $rows]]]);
    }

    private function sync(): void
    {
        (new SyncAccountsPayableSiigoJob())->handle(app(AccountPayableCopyService::class));
    }

    private function actingAsFull(): void
    {
        Sanctum::actingAs(User::where('username', 'operaciones')->firstOrFail());
    }

    private function saldoGuardado(): mixed
    {
        return app(AccountPayableCopyStore::class)->get('documents-1')['data'][0]['Saldo'] ?? null;
    }

    // ------------------------------------------------------------------ Con Siigo funcionando

    public function test_el_job_va_en_su_propia_cola_y_se_programa_despues_de_las_fotos(): void
    {
        Queue::fake();
        $this->artisan('siigo:sync-accounts-payable')->assertSuccessful();
        Queue::assertPushedOn('accounts-payable', SyncAccountsPayableSiigoJob::class);
    }

    public function test_con_siigo_funcionando_la_informacion_es_en_vivo_y_la_respuesta_no_cambia(): void
    {
        $this->sync();
        $this->saldo = 999;
        $this->actingAsFull();

        $this->getJson(self::API . '/documents/1?MsThirdPartyID=uuid-1')
            ->assertOk()->assertJsonPath('data.documents.0.Saldo', 999)->assertJsonMissingPath('data.saved_at');

        $this->getJson('/siigo/accounts_payable_providers')
            ->assertOk()->assertJsonPath('providers.0.TotalBalance', 999)->assertJsonMissingPath('saved_at');

        // Consultar no toca la copia: solo la escribe el job
        $this->assertSame(100, $this->saldoGuardado());
    }

    public function test_sin_copia_guardada_el_error_es_el_de_siempre(): void
    {
        $this->siigo = 'caido';
        $this->actingAsFull();

        $this->getJson(self::API . '/providers')->assertStatus(500);
        $this->getJson('/siigo/accounts_payable_providers')->assertStatus(500);
    }

    // ------------------------------------------------------------------ Con Siigo caído

    public function test_con_siigo_caido_la_api_responde_con_la_copia_y_su_fecha(): void
    {
        $this->sync();
        $this->siigo = 'caido';
        $this->actingAsFull();

        $this->getJson(self::API . '/settings')->assertOk()->assertJsonPath('data.saved_at', '2026-12-10 04:00:00');
        $this->getJson(self::API . '/providers')->assertOk()
            ->assertJsonPath('data.providers.0.FullName', 'PROVEEDOR UNO')->assertJsonPath('data.saved_at', '2026-12-10 04:00:00');
        $this->getJson(self::API . '/documents/1?MsThirdPartyID=uuid-1&all_data=1')->assertOk()
            ->assertJsonPath('data.documents.0.DueName', 'FC-1')->assertJsonPath('data.saved_at', '2026-12-10 04:00:00');
        $this->getJson(self::API . '/payments/1')->assertOk()
            ->assertJsonCount(1, 'data.payments')->assertJsonPath('data.payments.0.detalles.0.ACEntryID', 9);
    }

    public function test_con_siigo_caido_la_web_abre_y_avisa(): void
    {
        $this->sync();
        $this->siigo = 'caido';

        $this->get(\URL::temporarySignedRoute('siigo.account_payable', now()->addHour()))
            ->assertOk()->assertSee('let copySavedAt = "2026-12-10 04:00:00"', false);
        $this->getJson('/siigo/account_payable/1/documents?type=payment')->assertOk()
            ->assertJsonPath('payments.0.total', 30)->assertJsonPath('saved_at', '2026-12-10 04:00:00');
    }

    public function test_los_pagos_por_semana_de_la_copia_se_recortan_a_lo_guardado(): void
    {
        $this->sync();
        $this->siigo = 'caido';
        Carbon::setTestNow('2026-12-12 10:00:00');

        $this->getJson('/siigo/account_payable/payments_weekly?date_from=2026-12-01&date_to=2026-12-12')->assertOk()
            ->assertJsonPath('desde', '2026-12-01')->assertJsonPath('hasta', '2026-12-10')
            ->assertJsonCount(1, 'weeks')->assertJsonPath('weeks.0.total', 35);

        // Un rango que no está en la copia da el error de siempre, no una lista vacía
        $this->getJson('/siigo/account_payable/payments_weekly?date_from=2024-01-01&date_to=2024-01-31')->assertStatus(500);
    }

    public function test_si_solo_fallan_los_reportes_tambien_se_usa_la_copia(): void
    {
        $this->sync();
        $this->siigo = 'sin_reportes';

        $this->getJson('/siigo/accounts_payable_providers')->assertOk()->assertJsonPath('saved_at', '2026-12-10 04:00:00');
    }

    public function test_despues_de_comprobar_la_caida_no_se_espera_a_siigo_en_cada_consulta_y_al_volver_es_en_vivo(): void
    {
        $this->sync();
        $this->siigo = 'caido';
        $this->getJson('/siigo/accounts_payable_providers')->assertOk();

        $calls = $this->calls;
        $this->getJson('/siigo/account_payable/1/documents?MsThirdPartyID=uuid-1')->assertOk()->assertJsonStructure(['saved_at']);
        $this->assertSame($calls, $this->calls);

        $this->siigo = 'ok';
        Carbon::setTestNow(now()->addMinute());
        $this->getJson('/siigo/accounts_payable_providers')->assertOk()->assertJsonMissingPath('saved_at');
    }

    public function test_con_siigo_caido_no_se_crean_pagos_anticipos_ni_cruces(): void
    {
        $this->sync();
        $this->siigo = 'caido';
        $this->actingAsFull();
        $this->getJson(self::API . '/providers')->assertOk();

        $voucher = ['tipo' => 1, 'accion' => '0', 'origen' => 5, 'fecha' => '2026-12-10', 'valor' => 10, 'observaciones' => 'x'];
        $document = ['doc' => ['DueName' => 'FC-1', 'ACEntryID' => 10], 'covered' => 10];
        $receipt = ['doc' => ['DueName' => 'RP-1'], 'used' => 10];
        $provider = ['AccountID' => 1, 'MsThirdPartyID' => 'uuid-1'];

        $this->postJson(self::API . '/payment', $voucher + ['proveedor' => $provider, 'documentos' => [$document]])
            ->assertStatus(422)->assertJsonPath('error.message', 'Siigo no responde. No se pueden crear pagos, anticipos ni cruces hasta que vuelva.');

        $web = $voucher + ['proveedor' => json_encode($provider), 'documentos' => json_encode([$document]), 'recibos' => json_encode([$receipt])];
        foreach (['accounts_payment', 'accounts_advance', 'accounts_conciliation'] as $route) {
            $this->postJson("/siigo/{$route}", $web)->assertStatus(503);
        }
    }

    // ------------------------------------------------------------------ La sincronización nunca borra

    public function test_si_la_sincronizacion_falla_se_conserva_la_copia_anterior(): void
    {
        $this->sync();
        $this->saldo = 999;
        Carbon::setTestNow('2026-12-11 04:00:00');

        foreach (['caido', 'sin_reportes', 'incompleto'] as $state) {
            $this->siigo = $state;

            try {
                $this->sync();
                $this->fail("La sincronización con Siigo {$state} debía fallar.");
            } catch (\PHPUnit\Framework\AssertionFailedError $e) {
                throw $e;
            } catch (\Throwable) {
                $this->assertSame(100, $this->saldoGuardado());
            }
        }

        $this->siigo = 'ok';
        $this->sync();
        $this->assertSame(999, $this->saldoGuardado());
        $this->assertSame([], glob($this->path . '/*.tmp'));
    }

    public function test_el_reintento_no_repite_los_proveedores_que_ya_quedaron(): void
    {
        $since = now();
        $copy = app(AccountPayableCopyService::class);

        $this->assertSame(2, $copy->sync($since)['synced']);
        $this->assertSame(0, $copy->sync($since)['synced']);
    }

    public function test_si_siigo_pide_esperar_la_sincronizacion_espera_y_sigue_con_una_sola_sesion(): void
    {
        $this->limited = 3;
        $result = app(AccountPayableCopyService::class)->sync();

        $this->assertSame(['providers' => 2, 'synced' => 2, 'failed' => []], $result);
        // Tres rechazados y una sesión para todo, no una por proveedor
        $this->assertSame(4, $this->logins);
        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 12, 3);
    }

    public function test_si_siigo_no_deja_de_limitar_la_sincronizacion_termina_con_error(): void
    {
        $this->limited = 1000;

        $this->expectExceptionMessage('requests_limit');
        app(AccountPayableCopyService::class)->sync();
    }
}
