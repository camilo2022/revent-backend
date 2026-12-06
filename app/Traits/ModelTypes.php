<?php

namespace App\Traits;

use App\Models\Area;
use App\Models\Category;
use App\Models\Collection;
use App\Models\Color;
use App\Models\Permission;
use App\Models\Position;
use App\Models\Product;
use App\Models\Size;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\Trademark;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Modelos que se pueden relacionar en un campo `selectdinamic` de un formulario configurable (tipos de solicitud),
 * igual que en Kanri. Cada uno: label (nombre del catálogo), model, option (columna que se muestra) y, si aplica,
 * scope (filtro por usuario: las tiendas solo muestran las asignadas). Para agregar un catálogo basta una entrada aquí.
 */
trait ModelTypes
{
    public function getModelTypes(): array
    {
        return [
            'stores' => ['label' => 'Tiendas', 'model' => Store::class, 'option' => 'name', 'scope' => 'stores'],
            'suppliers' => ['label' => 'Proveedores', 'model' => Supplier::class, 'option' => 'name'],
            'areas' => ['label' => 'Áreas', 'model' => Area::class, 'option' => 'name'],
            'categories' => ['label' => 'Categorías', 'model' => Category::class, 'option' => 'name'],
            'trademarks' => ['label' => 'Marcas', 'model' => Trademark::class, 'option' => 'name'],
            'collections' => ['label' => 'Colecciones', 'model' => Collection::class, 'option' => 'name'],
            'colors' => ['label' => 'Colores', 'model' => Color::class, 'option' => 'name'],
            'sizes' => ['label' => 'Tallas', 'model' => Size::class, 'option' => 'name'],
            'products' => ['label' => 'Productos', 'model' => Product::class, 'option' => 'name'],
        ];
    }

    /** Consulta del catálogo para el usuario (las tiendas, solo las asignadas salvo acceso a todas). */
    protected function modelTypeQuery(string $key, User $user): Builder
    {
        $type = $this->getModelTypes()[$key];
        $query = $type['model']::query();

        if (($type['scope'] ?? null) === 'stores' && !$user->hasAccessToAllStores()) {
            $query->whereIn('id', $user->stores()->pluck('stores.id'));
        }

        return $query;
    }

    /** Opciones [{id, name}] del catálogo, filtradas por búsqueda y paginadas (máximo 50 por página). */
    protected function modelTypeOptions(string $key, User $user, ?string $search = null, int $page = 1, int $perPage = 20): array
    {
        $column = $this->getModelTypes()[$key]['option'];
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim((string) $search)) . '%';
        $perPage = max(1, min(50, $perPage));

        return $this->modelTypeQuery($key, $user)
            ->when(trim((string) $search) !== '', fn (Builder $q) => $q->where($column, 'LIKE', $like))
            ->orderBy($column)
            ->forPage(max(1, $page), $perPage)
            ->get(['id', $column])
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->{$column}])
            ->all();
    }

    /** Registros [{id, name}] de los ids que el usuario puede usar (los que no puede o no existen no vienen). */
    protected function modelTypeRecords(string $key, array $ids, User $user): array
    {
        $column = $this->getModelTypes()[$key]['option'];

        return $this->modelTypeQuery($key, $user)
            ->whereKey($ids)
            ->get(['id', $column])
            ->map(fn ($row) => ['id' => $row->id, 'name' => $row->{$column}])
            ->all();
    }

    /**
     * Modelos que se pueden elegir como destinatarios de una notificación (como en Kanri). `url` es el listado que consulta
     * el frontend y `group` indica que la lista trae, dentro de cada elemento, los registros que se eligen (los permisos
     * viven dentro de cada rol y los cargos dentro de cada área).
     */
    public function getModelTypesFromNotifications(): array
    {
        return [
            'permission' => [
                'label' => 'ROLES',
                'model' => Permission::class,
                'url' => '/authorization/roles/all',
                'value' => 'id',
                'option' => 'title',
                'group' => 'permissions',
            ],
            'position' => [
                'label' => 'ÁREAS',
                'model' => Position::class,
                'url' => '/organizational_structure/areas/all',
                'value' => 'id',
                'option' => 'name',
                'group' => 'positions',
            ],
            'user' => [
                'label' => 'USUARIOS',
                'model' => User::class,
                'url' => '/users/all',
                'value' => 'id',
                'option' => ['employee.person.names', 'employee.person.last_names'],
            ],
        ];
    }
}
