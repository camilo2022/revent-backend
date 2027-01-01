<?php

namespace App\Services\Siigo;

use App\Services\SiigoProductsCache;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Categoría de cada producto: el campo Modelo que tiene en Siigo, leído del catálogo que se guarda cada noche (el mismo que
 * usa compras por recepcionar). Así una categoría nueva aparece sola, sin listas de códigos.
 */
class SiigoProductModels
{
    private const KEY = 'SIIGO:PRODUCT-CATEGORIES';

    private const HOURS = 6;

    /** @var array{products:array<string,string>,types:array<string,string>}|null */
    private ?array $models = null;

    public function __construct(private SiigoProductsCache $catalog)
    {
    }

    /**
     * Un producto creado hoy todavía no está en el catálogo: toma el modelo que más usan los de su mismo tipo
     * (penúltima parte de la descripción) y, si tampoco hay, queda con esa parte.
     */
    public function of(string $code, string $type): string
    {
        $this->models ??= $this->load();

        return $this->models['products'][mb_strtoupper(trim($code))] ?? $this->models['types'][$type] ?? Str::ucfirst(Str::lower($type));
    }

    private function load(): array
    {
        if ($saved = Cache::get(self::KEY)) {
            return $saved;
        }

        $products = [];
        $count = [];
        $pages = (int) (Cache::get(SiigoProductsCache::META_KEY)['pages'] ?? 0);

        for ($page = 1; $page <= $pages; $page++) {
            foreach ($this->catalog->page($page) as $product) {
                // "TACON-NEU" y "TACON NEU" son el mismo
                $model = Str::ucfirst(Str::lower(Str::squish(str_replace(['-', '_'], ' ', (string) ($product['model'] ?? '')))));

                if ($model === '') {
                    continue;
                }

                $products[mb_strtoupper(trim((string) $product['code']))] = $model;

                if ($type = SiigoSalesCacheService::categoryAndSize((string) ($product['description'] ?? ''))) {
                    $count[$type[0]][$model] = ($count[$type[0]][$model] ?? 0) + 1;
                }
            }
        }

        $models = ['products' => $products, 'types' => array_map(function ($options) {
            arsort($options);

            return (string) array_key_first($options);
        }, $count)];

        if ($products) {
            Cache::put(self::KEY, $models, now()->addHours(self::HOURS));
        }

        return $models;
    }
}
