<?php

namespace Database\Seeders;

use App\Models\Item;
use App\Models\NotificationEvent;
use App\Models\NotificationType;
use App\Models\Permission;
use App\Models\Requisition;
use Illuminate\Database\Seeder;

/**
 * Notificaciones (como en Kanri): los ítems «Alertas de notificación» y «Eventos de notificación», el evento de la
 * solicitud con sus disparadores y variables, y las alertas por defecto (solicitud creada → quienes gestionan;
 * cambio de estado → quien la creó). Se puede correr varias veces: el evento se actualiza y las alertas que ya
 * existen (por nombre) no se tocan, para no pisar lo que el usuario configuró.
 *   php artisan db:seed --class=NotificationsSeeder   (después de ErpPermissionsSeeder)
 */
class NotificationsSeeder extends Seeder
{
    public function run(): void
    {
        $items = [
            NotificationType::ITEM_ID => ['Alertas de notificación', 'Alertas de un evento: disparador, condiciones, ícono, color, destinatarios, título y mensaje con variables y formatos.'],
            NotificationEvent::ITEM_ID => ['Eventos de notificación', 'Entidades que generan alertas (solicitudes): sus disparadores, los campos que sirven de condición y las variables de los mensajes.'],
        ];

        foreach ($items as $id => [$name, $description]) {
            if (Item::where('id', $id)->exists()) {
                continue;
            }

            // El id es fijo porque cada modelo lo usa como constante (ITEM_ID)
            $item = new Item();
            $item->forceFill(['id' => $id, 'name' => $name, 'description' => $description])->save();
        }

        foreach ($this->eventDefinitions() as $definition) {
            $event = NotificationEvent::key($definition['settings']['key'])->first() ?? new NotificationEvent();
            $event->name = $definition['name'];
            $event->description = $definition['description'];
            $event->settings = $definition['settings'];
            $event->save();
        }

        foreach ($this->alertDefinitions() as $definition) {
            if (NotificationType::withTrashed()->where('name', $definition['name'])->exists()) {
                continue;
            }

            $notification_type = new NotificationType();
            $notification_type->name = $definition['name'];
            $notification_type->description = $definition['description'];
            $notification_type->settings = $definition['settings'];
            $notification_type->save();

            foreach ($definition['relations'] as $model => $ids) {
                $notification_type->related($model)->sync($ids);
            }
        }
    }

    /**
     * Eventos de notificación. Cada uno trae `variables` (pestañas → grupos → campos) comunes a todas sus alertas y
     * `triggers`: qué modelo y método del observer lo dispara (`observer`), qué campos deben haber cambiado (`watch`), los
     * `fields` que una alerta usa como condición (`value` es lo que se guarda y `label` lo que se muestra) y sus `variables`.
     */
    public function eventDefinitions(): array
    {
        $catalog = $this->variableCatalog();
        $option = fn (string $value, string $label) => ['value' => $value, 'label' => $label];

        return [[
            'name' => 'SOLICITUD',
            'description' => 'ALERTAS DE LAS SOLICITUDES: CREACIÓN Y CAMBIO DE ESTADO',
            'settings' => [
                'key' => NotificationEvent::REQUISITION,
                'label' => 'SOLICITUD',
                'model' => Requisition::class,
                'variables' => [$catalog['requisition'], $catalog['creator'], $catalog['person']],
                'triggers' => [
                    [
                        'key' => 'created',
                        'label' => 'Creación de la solicitud',
                        'model' => Requisition::class,
                        'observer' => 'created',
                        'fields' => [],
                        'variables' => [],
                    ],
                    [
                        'key' => 'status_change',
                        'label' => 'Cambio de estado de la solicitud',
                        'model' => Requisition::class,
                        'observer' => 'updated',
                        'watch' => ['status'],
                        'fields' => [
                            ['key' => 'status', 'label' => 'Estado nuevo', 'type' => 'enum', 'options' => array_map(fn ($status) => $option($status, $status), Requisition::statuses())],
                        ],
                        'variables' => [[
                            'label' => 'Cambio',
                            'path' => 'change',
                            'groups' => [['title' => 'Estado', 'path' => '', 'fields' => [
                                ['label' => 'Estado anterior', 'field' => 'old', 'key' => 'change_old'],
                                ['label' => 'Estado nuevo', 'field' => 'new', 'key' => 'change_new'],
                            ]]],
                        ]],
                    ],
                ],
            ],
        ]];
    }

    /**
     * Alertas por defecto: cada una es un NotificationType con su evento, disparador, condiciones (vacías = siempre),
     * ícono, color, mensaje y destinatarios. Las variables del mensaje se escriben como {llave}.
     */
    public function alertDefinitions(): array
    {
        $labels = [];

        foreach ($this->eventDefinitions() as $definition) {
            $event = $definition['settings'];

            foreach ([$event['variables'], ...array_column($event['triggers'], 'variables')] as $tabs) {
                foreach ($tabs as $tab) {
                    foreach ($tab['groups'] as $group) {
                        foreach ($group['fields'] as $field) {
                            $labels[$field['key']] = $field['label'];
                        }
                    }
                }
            }
        }

        $alert = fn (string $name, string $description, string $trigger, array $conditions, string $icon, string $color, string $title, string $message, array $permissions, bool $notify_creator) => [
            'name' => $name,
            'description' => $description,
            'settings' => [
                'event' => NotificationEvent::REQUISITION,
                'trigger' => $trigger,
                'conditions' => $conditions,
                'icon' => $icon,
                'color' => $color,
                'title' => $title,
                'message' => $this->html($message, $labels),
                'recipients' => $permissions ? [['model_type' => Permission::class]] : [],
                'notify_creator' => $notify_creator,
                'exclude_actor' => false,
                'active' => true,
            ],
            'relations' => [
                Permission::class => Permission::whereIn('name', $permissions)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ],
        ];

        return [
            $alert('SOLICITUD CREADA', 'SE CREA UNA SOLICITUD; AVISO PARA QUIENES GESTIONAN LAS SOLICITUDES', 'created', [], 'cilNotes', '#0D9488', 'Nueva solicitud', 'Nueva solicitud N° {requisition_id} de {requisition_request_type}, creada por {creator_name}.', ['requisitions.manage'], false),
            $alert('SOLICITUD CAMBIÓ DE ESTADO', 'UNA SOLICITUD CAMBIA DE ESTADO; AVISO PARA QUIEN LA CREÓ', 'status_change', [], 'cilSwapHorizontal', '#3B82F6', 'Tu solicitud cambió de estado', 'Tu solicitud N° {requisition_id} de {requisition_request_type} pasó de {change_old} a {change_new}. Cambio de {user_name}.', [], true),
        ];
    }

    private function html(string $template, array $labels): string
    {
        $html = preg_replace_callback('/\{([a-z_]+)\}/', function ($match) use ($labels) {
            return '<span data-variable="' . $match[1] . '" class="var-chip">' . $labels[$match[1]] . '</span>';
        }, $template);

        return '<p>' . $html . '</p>';
    }

    private function variableCatalog(): array
    {
        $field = fn (string $label, string $path, string $key, string $type = 'text') => array_filter(
            ['label' => $label, 'field' => $path, 'key' => $key, 'type' => $type === 'text' ? null : $type],
            fn ($value) => $value !== null,
        );

        // Elemento de un catálogo sin código: se muestra por nombre, descripción o ambos
        $element = fn (string $label, string $path, string $key) => $field($label, $path, $key, 'entity') + ['formats' => ['name', 'description', 'name_description']];

        // Datos de un usuario (quien creó la solicitud o quien hizo la acción)
        $person = fn (string $label, string $path, string $prefix) => [
            'label' => $label,
            'path' => $path,
            'groups' => [
                ['title' => 'Datos del usuario', 'path' => '', 'fields' => [
                    $field('Nombre completo', 'name', "{$prefix}_name"),
                    $field('Usuario', 'username', "{$prefix}_username"),
                ]],
                ['title' => 'Datos del empleado', 'path' => 'employee', 'fields' => [
                    $element('Cargo', 'position', "{$prefix}_position"),
                    $element('Área', 'position.area.0', "{$prefix}_area"),
                ]],
                ['title' => 'Datos personales', 'path' => 'employee.person', 'fields' => [
                    $field('Nombres', 'names', "{$prefix}_names"),
                    $field('Apellidos', 'last_names', "{$prefix}_last_names"),
                    $field('Correo', 'email', "{$prefix}_email"),
                ]],
            ],
        ];

        return [
            'requisition' => [
                'label' => 'Solicitud',
                'path' => 'requisition',
                'groups' => [
                    ['title' => 'Identificación', 'path' => '', 'fields' => [
                        $field('N°', 'id', 'requisition_id'),
                        $element('Tipo de solicitud', 'request_type', 'requisition_request_type'),
                        $field('Fecha', 'date', 'requisition_date', 'date'),
                        $field('Estado', 'status', 'requisition_status'),
                        $field('Fecha de creación', 'created_at', 'requisition_created_at', 'datetime'),
                    ]],
                    ['title' => 'Detalle', 'path' => '', 'fields' => [
                        $field('Observación', 'observation', 'requisition_observation'),
                        $field('Observación del estado', 'status_observation', 'requisition_status_observation'),
                    ]],
                ],
            ],
            'creator' => $person('Creada por', 'creator', 'creator'),
            'person' => $person('Persona', 'user', 'user'),
        ];
    }
}
