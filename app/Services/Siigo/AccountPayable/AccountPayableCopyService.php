<?php

namespace App\Services\Siigo\AccountPayable;

use App\Services\Siigo\SiigoClient;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Consultas de cuentas por pagar con respaldo: siempre van a Siigo y, solo si Siigo falla, devuelven lo guardado en la
 * última sincronización nocturna (SyncAccountsPayableSiigoJob). Si Siigo responde, el resultado es el mismo de siempre.
 *
 * Cada consulta devuelve ['data' => ..., 'saved_at' => fecha de la copia, o null si la información es de Siigo].
 */
class AccountPayableCopyService
{
    private const DOWN_KEY = 'SIIGO:ACCOUNTS-PAYABLE:DOWN';

    private const SETTINGS = 'settings';
    private const PROVIDERS = 'providers';
    private const PAYMENTS = 'payments';
    private const DOCUMENTS = 'documents-';

    /** Proveedores seguidos con error tras los cuales se asume que Siigo se cayó y se deja para el siguiente intento. */
    private const MAX_CONSECUTIVE_FAILURES = 5;

    /** Veces que se espera en una misma consulta cuando Siigo responde que se pasó el límite de solicitudes. */
    private const MAX_WAITS = 12;

    public function __construct(
        private SiigoAccountPayableService $live,
        private AccountPayableCopyStore $store,
        private SiigoClient $siigo
    ) {
    }

    // ------------------------------------------------------------------
    // Consultas de las pantallas
    // ------------------------------------------------------------------

    public function screenData(): array
    {
        return $this->read(fn () => $this->live->screenData(), self::SETTINGS);
    }

    public function providers(bool $sync): array
    {
        return $this->read(fn () => $this->live->providers($sync), self::PROVIDERS);
    }

    /** La copia no trae la información completa (orden, bodegas, observaciones). */
    public function providerDocuments(string $thirdPartyId, int $accountId, bool $allData): array
    {
        return $this->read(
            fn () => $this->live->providerDocuments($thirdPartyId, $accountId, $allData),
            self::DOCUMENTS . $accountId
        );
    }

    public function paymentsByMonth(int $accountId): array
    {
        return $this->read(
            fn () => $this->live->paymentsByMonth($accountId),
            self::PAYMENTS,
            fn (array $copy) => $this->live->groupPaymentsByMonth(array_values(array_filter(
                $this->paymentsBetween($copy['rows'], now()->startOfYear(), now()),
                fn ($payment) => (int) ($payment['AccountID'] ?? 0) === $accountId
            )))
        );
    }

    /** Desde y hasta son los consultados; con la copia, se recortan a lo que está guardado. */
    public function weeklyPayments(Carbon $from, Carbon $to): array
    {
        return $this->read(
            fn () => [
                'desde' => $from->format('Y-m-d'),
                'hasta' => $to->format('Y-m-d'),
                'weeks' => $this->live->weeklyPayments($from, $to),
            ],
            self::PAYMENTS,
            function (array $copy) use ($from, $to) {
                $start = $from->copy()->max(Carbon::parse($copy['from'])->startOfDay());
                $end = $to->copy()->min(Carbon::parse($copy['to'])->endOfDay());

                if ($start->gt($end)) {
                    return null; // nada de lo pedido está guardado
                }

                return [
                    'desde' => $start->format('Y-m-d'),
                    'hasta' => $end->format('Y-m-d'),
                    'weeks' => $this->live->groupPaymentsByWeek($this->paymentsBetween($copy['rows'], $start, $end), $start, $end),
                ];
            }
        );
    }

    /**
     * Los pagos, anticipos y cruces solo se crean con Siigo respondiendo. Con Siigo funcionando no hace ninguna llamada.
     *
     * @throws AccountPayableException 503
     */
    public function ensureOnline(): void
    {
        if ($this->markedDown() && !$this->responds()) {
            throw new AccountPayableException('Siigo no responde. No se pueden crear pagos, anticipos ni cruces hasta que vuelva.', 503);
        }
    }

    /**
     * @param callable $query consulta en Siigo
     * @param callable|null $fromCopy convierte la copia en la respuesta; null si no contiene lo pedido
     */
    private function read(callable $query, string $name, ?callable $fromCopy = null): array
    {
        // Sin copia guardada la consulta es exactamente la de siempre, con su mismo error
        if (!$this->store->has($name)) {
            return ['data' => $query(), 'saved_at' => null];
        }

        if ($this->markedDown() && ($copy = $this->copy($name, $fromCopy))) {
            return $copy;
        }

        try {
            return ['data' => $this->withMaxWait($query), 'saved_at' => null];
        } catch (\Throwable $e) {
            $copy = $this->copy($name, $fromCopy);

            if (!$copy) {
                throw $e;
            }

            Log::warning("[Cuentas por pagar] Siigo falló; se muestra la copia del {$copy['saved_at']}: " . mb_substr($e->getMessage(), 0, 300));
            $this->responds();

            return $copy;
        }
    }

    private function copy(string $name, ?callable $fromCopy): ?array
    {
        $copy = $this->store->get($name);

        if (!$copy) {
            return null;
        }

        $data = $fromCopy ? $fromCopy($copy['data']) : $copy['data'];

        return $data === null ? null : ['data' => $data, 'saved_at' => $copy['saved_at']];
    }

    /** Con copia guardada no vale la pena esperar 10 minutos cada petición. Solo afecta a esta consulta. */
    private function withMaxWait(callable $query): mixed
    {
        $timeout = config('siigo.http.timeout');
        config(['siigo.http.timeout' => config('siigo.account_payable_copy.max_wait')]);

        try {
            return $query();
        } finally {
            config(['siigo.http.timeout' => $timeout]);
        }
    }

    private function markedDown(): bool
    {
        return (bool) Cache::get(self::DOWN_KEY);
    }

    /** Prueba la autenticación de Siigo y recuerda por unos segundos si está caído. */
    private function responds(): bool
    {
        if ($this->siigo->online(config('siigo.account_payable_copy.auth_wait'))) {
            Cache::forget(self::DOWN_KEY);

            return true;
        }

        Cache::put(self::DOWN_KEY, true, config('siigo.account_payable_copy.retry_after'));

        return false;
    }

    private function paymentsBetween(array $payments, Carbon $from, Carbon $to): array
    {
        [$from, $to] = [$from->format('Y-m-d'), $to->format('Y-m-d')];

        return array_values(array_filter($payments, function ($payment) use ($from, $to) {
            if (empty($payment['DocDate'])) {
                return false;
            }

            $date = Carbon::parse($payment['DocDate'])->format('Y-m-d');

            return $date >= $from && $date <= $to;
        }));
    }

    // ------------------------------------------------------------------
    // Sincronización nocturna
    // ------------------------------------------------------------------

    /**
     * Guarda la copia de todo. Cada archivo se reemplaza solo cuando su consulta llegó completa; lo que falle conserva
     * la copia anterior. En un reintento se saltan los proveedores que ya quedaron guardados desde $since.
     *
     * @return array{providers:int, synced:int, failed:array<int,string>}
     */
    public function sync(?Carbon $since = null): array
    {
        $this->live->syncing = true;

        $this->store->put(self::SETTINGS, $this->patiently(fn () => $this->live->screenData()));

        $providers = $this->patiently(fn () => $this->live->providers(false));

        if (!$providers) {
            throw new \RuntimeException('Siigo devolvió la lista de proveedores vacía.');
        }

        $this->store->put(self::PROVIDERS, $providers);

        [$from, $to] = [now()->subMonths(config('siigo.account_payable_copy.months'))->startOfMonth(), now()];
        $this->store->put(self::PAYMENTS, [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rows' => $this->patiently(fn () => $this->live->payments($from, $to)),
        ]);

        $synced = 0;
        $consecutive = 0;
        $failed = [];

        foreach ($providers as $provider) {
            $accountId = (int) $provider['AccountID'];
            $name = self::DOCUMENTS . $accountId;

            if ($since && ($savedAt = $this->store->get($name)['saved_at'] ?? null) && Carbon::parse($savedAt)->gte($since)) {
                continue;
            }

            Sleep::for(config('siigo.account_payable_copy.pause_ms'))->milliseconds();

            try {
                $this->store->put($name, $this->patiently(fn () => $this->live->providerDocuments($provider['MsThirdPartyID'], $accountId, false)));
                $synced++;
                $consecutive = 0;
            } catch (\Throwable $e) {
                $failed[$accountId] = mb_substr($e->getMessage(), 0, 200);

                if (++$consecutive >= self::MAX_CONSECUTIVE_FAILURES) {
                    throw new \RuntimeException("Siigo dejó de responder después de {$synced} proveedores: " . $failed[$accountId], 0, $e);
                }
            }
        }

        return ['providers' => count($providers), 'synced' => $synced, 'failed' => $failed];
    }

    /** Si Siigo frena por límite de solicitudes, espera lo que pide y repite la misma consulta; otro error sale de una vez. */
    private function patiently(callable $query): mixed
    {
        for ($waits = 0; ; $waits++) {
            try {
                return $query();
            } catch (\Throwable $e) {
                $this->live->forgetSession();

                if ($waits >= self::MAX_WAITS || !preg_match('/requests_limit|rate limit/i', $e->getMessage())) {
                    throw $e;
                }

                $seconds = preg_match('/in (\d+) second/i', $e->getMessage(), $match) ? (int) $match[1] : 15;
                Sleep::for(min($seconds, 120) + 2)->seconds();
            }
        }
    }
}
