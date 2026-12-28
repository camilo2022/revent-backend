<?php

namespace App\Services\Siigo;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;

/**
 * Pausas y reintentos al crear documentos en Siigo (órdenes de compra, traslados).
 *
 * POR QUÉ EXISTE: Siigo rechaza con "duplicidad" dos peticiones de creación que
 * llegan en el mismo segundo, aunque no sean realmente el mismo documento
 * (falso duplicado). Para evitarlo se espera entre un documento y el siguiente,
 * y si Siigo igual responde duplicidad se espera y se reintenta.
 * Los tiempos y el número de intentos viven en config('siigo.retry') y no deben acortarse.
 */
class SiigoRetryPolicy
{
    /** Pausa obligatoria entre la creación de un documento y la del siguiente. */
    public function pauseBetweenDocuments(): void
    {
        sleep($this->documentPauseSeconds());
    }

    public function documentPauseSeconds(): int
    {
        return (int) config('siigo.retry.document_pause_seconds');
    }

    public function duplicateWaitSeconds(): int
    {
        return (int) config('siigo.retry.duplicate_wait_seconds');
    }

    /** ¿Se debe reintentar? Solo si Siigo dice "duplicidad" y aún quedan intentos. */
    public function shouldRetryDuplicate(?string $message, int $attempt): bool
    {
        return $message !== null
            && str_contains($message, 'duplicidad')
            && $attempt < (int) config('siigo.retry.duplicate_max_attempts');
    }

    /** Espera antes de reintentar un falso duplicado. */
    public function waitBeforeDuplicateRetry(): void
    {
        sleep($this->duplicateWaitSeconds());
    }

    /** Texto para el correo: cuántas veces se intentó. */
    public function attemptsText(int $attempt, string $persisted): string
    {
        return $attempt > 1
            ? "Se intentó {$attempt} veces (con espera de {$this->duplicateWaitSeconds()} segundos entre cada intento) y {$persisted}"
            : 'Se intentó 1 vez.';
    }

    public function consultMaxAttempts(): int
    {
        return (int) config('siigo.retry.consult_max_attempts');
    }

    /**
     * Reintentos para CONSULTAS (no para crear documentos) cuando Siigo no está disponible
     * (502/503/504 "no healthy upstream", "Inconveniente técnico" de los reportes o sin conexión): 5 intentos con espera creciente (5, 10, 15, 20 s).
     * Con $throw = false devuelve la respuesta fallida en vez de lanzar la excepción.
     */
    public function retryWhenUnavailable(PendingRequest $request, bool $throw = true): PendingRequest
    {
        return $request->retry(
            5,
            fn (int $attempt) => $attempt * 5000,
            fn (\Throwable $e) => $e instanceof ConnectionException
                || ($e instanceof RequestException && $this->isTransientFault($e->response)),
            $throw
        );
    }

    /**
     * Fallas pasajeras del servidor de Siigo: sin servicio (502/503/504) o un 400 "The ConnectionString property has not
     * been initialized", que es una instancia suya mal configurada y a los segundos la misma consulta funciona.
     * Solo se usa para CONSULTAS: nunca para decidir si se reenvía la creación de un documento.
     */
    public function isTransientFault(Response $response): bool
    {
        return in_array($response->status(), [502, 503, 504], true)
            || ($response->status() === 400 && str_contains($response->body(), 'ConnectionString property has not been initialized'))
            // Los reportes (acreport) a veces responden 500 "Inconveniente técnico..." y la misma consulta funciona a los segundos
            || ($response->status() === 500 && str_contains($response->body(), 'Inconveniente técnico'));
    }

    /** Espera creciente al leer la orden recién creada: paso * número de intento. */
    public function consultWaitSeconds(int $attempt): int
    {
        return (int) config('siigo.retry.consult_wait_step_seconds') * $attempt;
    }
}
