<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Spatie\Permission\PermissionRegistrar;

/**
 * Permisos del ERP (colecciones, fichas técnicas, órdenes de producción) y el nombre correcto de los de cargos.
 * Se puede correr varias veces (o solo, en una base ya sembrada): crea lo que falta y no repite nada.
 *   php artisan db:seed --class=ErpPermissionsSeeder
 */
class ErpPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        // Las rutas de cargos usan `organizational_structure.areas.positions.*`, pero el seeder original los creó
        // como `organizational_structure.positions.*`. Se renombran (conservan su id, así las asignaciones siguen).
        foreach (['all', 'find', 'store', 'update', 'delete', 'restore', 'authorization.assign', 'authorization.remove'] as $action) {
            $old = Permission::where('name', "organizational_structure.positions.{$action}")->first();

            if ($old && !Permission::where('name', "organizational_structure.areas.positions.{$action}")->exists()) {
                $old->update(['name' => "organizational_structure.areas.positions.{$action}"]);
            }
        }

        // El permiso de gestión de solicitudes se llamaba requisitions.change_status: se renombra (conserva su id y sus asignaciones)
        $old = Permission::where('name', 'requisitions.change_status')->first();

        if ($old && !Permission::where('name', 'requisitions.manage')->exists()) {
            $old->update(['name' => 'requisitions.manage', 'title' => 'Gestionar solicitudes']);
        }

        $groups = [
            [
                'role' => ['name' => 'request_types', 'title' => 'Tipos de solicitud', 'description' => 'Gestión de los tipos de solicitud y la estructura de sus formularios.'],
                'permissions' => [
                    ['name' => 'request_types.all', 'title' => 'Listar tipos de solicitud', 'description' => 'Permite listar tipos de solicitud.'],
                    ['name' => 'request_types.find', 'title' => 'Consultar tipo de solicitud', 'description' => 'Permite consultar un tipo de solicitud.'],
                    ['name' => 'request_types.store', 'title' => 'Crear tipo de solicitud', 'description' => 'Permite crear tipos de solicitud con sus campos.'],
                    ['name' => 'request_types.update', 'title' => 'Actualizar tipo de solicitud', 'description' => 'Permite actualizar tipos de solicitud y sus campos.'],
                    ['name' => 'request_types.delete', 'title' => 'Eliminar tipo de solicitud', 'description' => 'Permite inactivar tipos de solicitud.'],
                    ['name' => 'request_types.restore', 'title' => 'Restaurar tipo de solicitud', 'description' => 'Permite restaurar tipos de solicitud.'],
                ],
            ],
            [
                // Lo normal: cada quien crea y ve solo sus solicitudes
                'role' => ['name' => 'requisitions', 'title' => 'Solicitudes', 'description' => 'Crear solicitudes y ver, editar o anular las propias.'],
                'permissions' => [
                    ['name' => 'requisitions.all', 'title' => 'Listar mis solicitudes', 'description' => 'Permite listar las solicitudes propias.'],
                    ['name' => 'requisitions.find', 'title' => 'Consultar solicitud', 'description' => 'Permite consultar una solicitud propia.'],
                    ['name' => 'requisitions.store', 'title' => 'Crear solicitud', 'description' => 'Permite crear solicitudes.'],
                    ['name' => 'requisitions.update', 'title' => 'Actualizar solicitud', 'description' => 'Permite editar una solicitud propia mientras esté pendiente.'],
                    ['name' => 'requisitions.delete', 'title' => 'Anular solicitud', 'description' => 'Permite anular una solicitud propia mientras esté pendiente.'],
                    ['name' => 'requisitions.restore', 'title' => 'Reactivar solicitud', 'description' => 'Permite reactivar una solicitud propia anulada.'],
                ],
            ],
            [
                // Especial: quien gestiona ve las de todos y cambia su estado
                'role' => ['name' => 'requisitions.management', 'title' => 'Gestión de solicitudes', 'description' => 'Ver las solicitudes de todos y cambiar su estado.'],
                'permissions' => [
                    ['name' => 'requisitions.view_all', 'title' => 'Ver todas las solicitudes', 'description' => 'Permite ver las solicitudes de todos los usuarios.'],
                    ['name' => 'requisitions.manage', 'title' => 'Gestionar solicitudes', 'description' => 'Permite gestionar solicitudes: pasarlas a revisión, aprobarlas, ponerlas en proceso, completarlas o rechazarlas.'],
                ],
            ],
            [
                // Las notificaciones de cada quien (la campana) no piden permiso; esto es configurar las alertas
                'role' => ['name' => 'notification_types', 'title' => 'Tipos de notificación', 'description' => 'Configuración de las alertas de notificación: disparador, mensaje y destinatarios.'],
                'permissions' => [
                    ['name' => 'notification_types.all', 'title' => 'Listar tipos de notificación', 'description' => 'Permite listar las alertas de notificación.'],
                    ['name' => 'notification_types.find', 'title' => 'Consultar tipo de notificación', 'description' => 'Permite consultar una alerta de notificación.'],
                    ['name' => 'notification_types.store', 'title' => 'Crear alerta de notificación', 'description' => 'Permite crear alertas de notificación dentro de un evento.'],
                    ['name' => 'notification_types.update', 'title' => 'Actualizar tipo de notificación', 'description' => 'Permite configurar el ícono, el color, el mensaje y los destinatarios de una alerta.'],
                    ['name' => 'notification_types.delete', 'title' => 'Inactivar tipo de notificación', 'description' => 'Permite inactivar alertas de notificación.'],
                    ['name' => 'notification_types.restore', 'title' => 'Restaurar tipo de notificación', 'description' => 'Permite reactivar alertas de notificación.'],
                ],
            ],
            [
                'role' => ['name' => 'collections', 'title' => 'Colecciones', 'description' => 'Gestión de colecciones.'],
                'permissions' => [
                    ['name' => 'collections.all', 'title' => 'Listar colecciones', 'description' => 'Permite listar colecciones.'],
                    ['name' => 'collections.find', 'title' => 'Consultar colección', 'description' => 'Permite consultar una colección.'],
                    ['name' => 'collections.store', 'title' => 'Crear colección', 'description' => 'Permite crear colecciones.'],
                    ['name' => 'collections.update', 'title' => 'Actualizar colección', 'description' => 'Permite actualizar colecciones.'],
                    ['name' => 'collections.delete', 'title' => 'Eliminar colección', 'description' => 'Permite eliminar colecciones.'],
                    ['name' => 'collections.restore', 'title' => 'Restaurar colección', 'description' => 'Permite restaurar colecciones.'],
                ],
            ],
            [
                // Lo normal: cada tienda ve solo el suyo
                'role' => ['name' => 'stores.budgets', 'title' => 'Presupuesto de la tienda', 'description' => 'Ver el presupuesto de ventas de las tiendas asignadas.'],
                'permissions' => [
                    ['name' => 'stores.budgets.all', 'title' => 'Listar presupuestos de la tienda', 'description' => 'Permite listar los presupuestos de ventas de las tiendas asignadas.'],
                    ['name' => 'stores.budgets.find', 'title' => 'Consultar presupuesto de la tienda', 'description' => 'Permite ver el presupuesto de un mes, día por día.'],
                ],
            ],
            [
                // Especial: quien arma los presupuestos los ve y los carga en cualquier tienda
                'role' => ['name' => 'stores.budgets.management', 'title' => 'Gestión de presupuestos', 'description' => 'Ver y cargar el presupuesto de ventas de todas las tiendas.'],
                'permissions' => [
                    ['name' => 'stores.budgets.view_all', 'title' => 'Presupuesto de todas las tiendas', 'description' => 'Permite operar el presupuesto de cualquier tienda, no solo de las asignadas.'],
                    ['name' => 'stores.budgets.template', 'title' => 'Descargar plantilla de presupuesto', 'description' => 'Permite descargar la plantilla con las ventas del año anterior y sincronizar el mes si hace falta.'],
                    ['name' => 'stores.budgets.store', 'title' => 'Cargar presupuesto', 'description' => 'Permite cargar o reemplazar el presupuesto de un mes.'],
                ],
            ],
            [
                'role' => ['name' => 'sales_compliance', 'title' => 'Cumplimiento de ventas', 'description' => 'Ver el ranking de cumplimiento de ventas de todas las tiendas.'],
                'permissions' => [
                    ['name' => 'sales_compliance.all', 'title' => 'Ver cumplimiento de ventas', 'description' => 'Permite ver el tablero de cumplimiento del presupuesto de todas las tiendas.'],
                ],
            ],
            [
                'role' => ['name' => 'sales_comparison', 'title' => 'Comparativo de ventas', 'description' => 'Ver el comparativo de ventas de todas las tiendas.'],
                'permissions' => [
                    ['name' => 'sales_comparison.all', 'title' => 'Ver comparativo de ventas', 'description' => 'Permite ver la venta de cada tienda al corte frente al mes anterior y al mismo mes del año pasado.'],
                ],
            ],
            [
                'role' => ['name' => 'reports', 'title' => 'Reportes', 'description' => 'Consulta y exportación de reportes.'],
                'permissions' => [
                    ['name' => 'reports.all', 'title' => 'Listar reportes', 'description' => 'Permite listar los reportes disponibles.'],
                    ['name' => 'reports.find', 'title' => 'Consultar reporte', 'description' => 'Permite consultar los campos y filtros de un reporte.'],
                    ['name' => 'reports.generate', 'title' => 'Generar reporte', 'description' => 'Permite generar un reporte con los campos y filtros elegidos.'],
                    ['name' => 'reports.export', 'title' => 'Exportar reporte', 'description' => 'Permite exportar un reporte a Excel.'],
                ],
            ],
            [
                'role' => ['name' => 'technical_sheets', 'title' => 'Fichas técnicas', 'description' => 'Gestión de fichas técnicas.'],
                'permissions' => [
                    ['name' => 'technical_sheets.all', 'title' => 'Listar fichas técnicas', 'description' => 'Permite listar fichas técnicas.'],
                    ['name' => 'technical_sheets.find', 'title' => 'Consultar ficha técnica', 'description' => 'Permite consultar una ficha técnica.'],
                    ['name' => 'technical_sheets.store', 'title' => 'Crear ficha técnica', 'description' => 'Permite crear fichas técnicas.'],
                    ['name' => 'technical_sheets.update', 'title' => 'Actualizar ficha técnica', 'description' => 'Permite actualizar fichas técnicas.'],
                    ['name' => 'technical_sheets.reviewed', 'title' => 'Enviar ficha técnica a revisión', 'description' => 'Permite enviar fichas técnicas a revisión.'],
                    ['name' => 'technical_sheets.approved', 'title' => 'Aprobar ficha técnica', 'description' => 'Permite aprobar fichas técnicas.'],
                    ['name' => 'technical_sheets.canceled', 'title' => 'Cancelar ficha técnica', 'description' => 'Permite cancelar fichas técnicas.'],
                ],
            ],
            [
                'role' => ['name' => 'production_orders', 'title' => 'Órdenes de producción', 'description' => 'Gestión de órdenes de producción.'],
                'permissions' => [
                    ['name' => 'production_orders.all', 'title' => 'Listar órdenes de producción', 'description' => 'Permite listar órdenes de producción.'],
                    ['name' => 'production_orders.find', 'title' => 'Consultar orden de producción', 'description' => 'Permite consultar una orden de producción.'],
                    ['name' => 'production_orders.store', 'title' => 'Crear orden de producción', 'description' => 'Permite crear órdenes de producción.'],
                    ['name' => 'production_orders.update', 'title' => 'Actualizar orden de producción', 'description' => 'Permite actualizar órdenes de producción.'],
                    ['name' => 'production_orders.approved', 'title' => 'Aprobar orden de producción', 'description' => 'Permite aprobar órdenes de producción.'],
                    ['name' => 'production_orders.canceled', 'title' => 'Cancelar orden de producción', 'description' => 'Permite cancelar órdenes de producción.'],
                ],
            ],
        ];

        $created = [];

        foreach ($groups as $group) {
            $role = Role::firstOrCreate(['name' => $group['role']['name']], [
                'title' => $group['role']['title'],
                'description' => $group['role']['description'],
            ]);

            foreach ($group['permissions'] as $item) {
                $permission = Permission::firstOrCreate(['name' => $item['name']], [
                    'title' => $item['title'],
                    'description' => $item['description'],
                ]);

                $role->givePermissionTo($permission);
                $created[] = $permission;
            }
        }

        // Quienes ya administran permisos de usuarios reciben los permisos nuevos (los demás se asignan desde Usuarios)
        User::permission('users.authorization.assign')->get()->each->givePermissionTo($created);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
