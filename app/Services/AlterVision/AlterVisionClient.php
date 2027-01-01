<?php

namespace App\Services\AlterVision;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** API de AlterVision (contador de personas de las tiendas). Solo lectura. Documentación: https://docs.painelalter.com/es */
class AlterVisionClient
{
    /** Tipo de evento 1 = personas que entran. */
    private const ENTRY = 1;

    /** Tipo de evento 11 = grupos que entran (una familia cuenta una vez). */
    private const GROUP = 11;

    /** @return array<int,array{id:int,alias_id:string,name:string}> */
    public function stores(): array
    {
        return $this->get('/api/getStores');
    }

    /** @return array<int,array<int|string,int>> hora => [alias => grupos que entraron], con la misma corrección de entriesOfDay */
    public function groupsPerHour(string $date): array
    {
        $hours = [];

        // Las llaves llegan como "2026-12-28-7h"
        foreach ($this->get('/api/v2/countAdjusted', ['dateBegin' => $date, 'dateEnd' => $date, 'groupBy' => 'day-hour', 'eventType' => self::GROUP]) as $key => $stores) {
            $hours[(int) substr($key, strlen($date) + 1)] = $stores;
        }

        return $hours;
    }

    /**
     * Entradas de un día por tienda, corregidas por el tiempo en que la cámara no estuvo activa (lo que recomienda AlterVision).
     *
     * @return array{people:array<int|string,int>,groups:array<int|string,int>} alias => cantidad
     */
    public function entriesOfDay(string $date): array
    {
        $entries = fn (int $type) => $this->get('/api/v2/countAdjusted', ['dateBegin' => $date, 'dateEnd' => $date, 'groupBy' => 'day', 'eventType' => $type])[$date] ?? [];

        return ['people' => $entries(self::ENTRY), 'groups' => $entries(self::GROUP)];
    }

    private function get(string $path, array $query = []): array
    {
        $response = Http::withBasicAuth((string) config('services.altervision.username'), (string) config('services.altervision.password'))
            ->acceptJson()
            ->timeout(60)
            ->get(rtrim((string) config('services.altervision.url'), '/') . $path, $query);

        if ($response->status() === 401) {
            throw new AlterVisionAccessException('AlterVision no aceptó el usuario o la clave configurados.');
        }

        if (!$response->successful() || !is_array($response->json())) {
            throw new RuntimeException("AlterVision respondió {$response->status()} en {$path}.");
        }

        return $response->json();
    }
}
