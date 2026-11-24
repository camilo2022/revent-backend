<?php

namespace Database\Seeders;

use App\Models\Collection;
use App\Models\Item;
use App\Models\RequestType;
use Illuminate\Database\Seeder;

/**
 * Ítems del ERP cuyos registros viven en subitems, como marcas, colores y tallas: "Colecciones" y "Tipos de solicitud".
 * Se puede correr varias veces (o solo, en una base ya sembrada):
 *   php artisan db:seed --class=ErpItemsSeeder
 */
class ErpItemsSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            Collection::ITEM_ID => ['Colecciones', 'Listado de colecciones de producto del año.'],
            RequestType::ITEM_ID => ['Tipos de solicitud', 'Tipos de solicitud con la estructura de campos de su formulario.'],
        ];

        foreach ($items as $id => [$name, $description]) {
            if (Item::where('id', $id)->exists()) {
                continue;
            }

            // El id es fijo porque cada modelo de catálogo lo usa como constante (ITEM_ID)
            $item = new Item();
            $item->forceFill(['id' => $id, 'name' => $name, 'description' => $description])->save();
        }
    }
}
