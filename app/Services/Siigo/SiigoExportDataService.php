<?php

namespace App\Services\Siigo;

use App\Services\SiigoInventoryService;
use Carbon\Carbon;
use Generator;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * Datos de los reportes de inventario y de compras con las mismas consultas de siempre a la API de Siigo, pero pidiendo
 * varias páginas a la vez en lugar de una por una.
 */
class SiigoExportDataService
{
    private const ATTEMPTS = 6;

    private const INVENTORY_FILE = 'tmp/exports/inventory-data';

    /** El reporte de inventario son dos archivos (positivo y negativo) que se piden juntos: el segundo usa la descarga del primero. */
    private const INVENTORY_MINUTES = 15;

    public function __construct(private SiigoClient $client, private SiigoInventoryService $inventory)
    {
    }

    /** @return array{purchases:array,products:array} fechas de compra y productos del reporte de inventario */
    public function inventory(array $filters): array
    {
        $query = array_intersect_key($filters, array_flip(['type', 'page_size']));
        $key = md5(json_encode($query));
        $disk = Storage::disk('local');

        // Si los dos archivos se arman al tiempo, uno espera la descarga del otro
        return Cache::lock('SIIGO:INVENTORY-EXPORT', 1800)->block(1800, function () use ($query, $key, $disk) {
            $saved = $disk->exists(self::INVENTORY_FILE) ? @unserialize($disk->get(self::INVENTORY_FILE), ['allowed_classes' => false]) : null;

            if (is_array($saved) && $saved['key'] === $key && $saved['at'] > now()->subMinutes(self::INVENTORY_MINUTES)->timestamp) {
                return $saved['data'];
            }

            unset($saved);
            $token = $this->client->token();
            $data = ['purchases' => $this->purchaseDates($token), 'products' => $this->products($token, $query)];
            $disk->put(self::INVENTORY_FILE, serialize(['key' => $key, 'at' => now()->timestamp, 'data' => $data]));

            return $data;
        });
    }

    /** Las dos fechas de compra más antiguas de cada producto en cada bodega: [código => [bodega => fechas]]. */
    public function purchaseDates(string $token): array
    {
        $dates = [];

        foreach ($this->pages(config('siigo.endpoints.api.purchases'), $token) as $results) {
            $this->inventory->processPurchase($results, $dates);
        }

        return $dates;
    }

    /** Productos como los entrega Siigo, en su mismo orden, solo con lo que usan los reportes y las bodegas con saldo. */
    public function products(string $token, array $query = []): array
    {
        $products = [];

        foreach ($this->pages(config('siigo.endpoints.api.products'), $token, $query) as $results) {
            foreach ($results as $product) {
                // Si crean un producto mientras se descarga, las páginas se corren y uno puede venir dos veces
                $products[$product['id']] = [
                    'code' => $product['code'] ?? null,
                    'name' => $product['name'] ?? null,
                    'account_group' => $product['account_group'] ?? null,
                    'additional_fields' => $product['additional_fields'] ?? null,
                    'warehouses' => array_values(array_filter($product['warehouses'] ?? [], fn ($warehouse) => ($warehouse['quantity'] ?? 0) != 0)),
                ];
            }
        }

        return array_values($products);
    }

    /** Modelo de cada producto: [código => ['model' => ...]]. */
    public function productModels(string $token): array
    {
        $models = [];

        foreach ($this->pages(config('siigo.endpoints.api.products'), $token) as $results) {
            foreach ($results as $product) {
                if (isset($product['code'])) {
                    $models[$product['code']] = ['model' => $product['additional_fields']['model'] ?? null];
                }
            }
        }

        return $models;
    }

    /**
     * Compras con fecha dentro del rango. Siigo no filtra por fecha, pero las entrega de la última creada a la primera:
     * se deja de leer al llegar a las creadas un mes antes del rango (margen para las que se hicieron con fecha futura).
     */
    public function purchases(string $token, ?string $start, ?string $end): array
    {
        $start = $start ? Carbon::parse($start) : null;
        $end = $end ? Carbon::parse($end) : null;
        $limit = $start?->copy()->subMonth()->format('Y-m-d');
        $purchases = [];

        foreach ($this->pages(config('siigo.endpoints.api.purchases'), $token) as $results) {
            foreach ($results as $purchase) {
                $date = Carbon::parse($purchase['date']);

                if ((!$start || $date->gte($start)) && (!$end || $date->lte($end))) {
                    $purchases[$purchase['id']] = $purchase;
                }
            }

            if ($limit && max(array_map(fn ($purchase) => $purchase['metadata']['created'] ?? '9999', $results) ?: ['9999']) < $limit) {
                break;
            }
        }

        return array_values($purchases);
    }

    /** Páginas de un listado, en orden. La primera dice cuántas son. */
    private function pages(string $endpoint, string $token, array $query = []): Generator
    {
        $query = array_filter($query, fn ($value) => $value !== null && $value !== '') + ['page_size' => 100];
        $first = $this->fetch($endpoint, $token, $query, [1])[1];

        yield $first['results'] ?? [];

        $last = (int) ceil(($first['pagination']['total_results'] ?? 0) / $query['page_size']);

        for ($page = 2; $page <= $last; $page += config('siigo.exports.pool')) {
            $pages = range($page, min($last, $page + config('siigo.exports.pool') - 1));

            foreach ($this->fetch($endpoint, $token, $query, $pages) as $data) {
                yield $data['results'] ?? [];
            }
        }
    }

    /** @return array<int,array> página => respuesta. Las que fallen se repiten; si una no responde, falla todo el reporte. */
    private function fetch(string $endpoint, string $token, array $query, array $pages): array
    {
        $done = [];

        for ($attempt = 1; ; $attempt++) {
            $pending = array_values(array_diff($pages, array_keys($done)));

            $responses = Http::pool(fn ($pool) => array_map(fn ($page) => $pool->as((string) $page)
                ->withHeaders(['Authorization' => $token, 'Partner-Id' => config('siigo.partner_id')])
                ->acceptJson()
                ->timeout(180)
                ->get($this->client->url('api', $endpoint), $query + ['page' => $page]), $pending));

            $error = '';

            foreach ($pending as $page) {
                $response = $responses[(string) $page] ?? null;

                if ($response instanceof Response && $response->successful() && is_array($response->json('results'))) {
                    $done[$page] = $response->json();
                } else {
                    $error = $response instanceof Response ? $response->status() . ' ' . $response->body() : ($response instanceof \Throwable ? $response->getMessage() : 'sin respuesta');
                }
            }

            if (count($done) === count($pages)) {
                ksort($done);

                return $done;
            }

            if ($attempt === self::ATTEMPTS) {
                throw new \RuntimeException("Siigo no respondió {$endpoint}: {$error}");
            }

            sleep(min(30, 5 * $attempt));
        }
    }
}
