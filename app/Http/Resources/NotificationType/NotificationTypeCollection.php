<?php

namespace App\Http\Resources\NotificationType;

use App\Models\NotificationEvent;
use App\Services\NotificationService;
use App\Traits\ModelTypes;
use Illuminate\Http\Resources\Json\ResourceCollection;

class NotificationTypeCollection extends ResourceCollection
{
    use ModelTypes;

    public function toArray($request)
    {
        return [
            'notification_types' => $this->collection->map(fn ($notification_type) => NotificationTypeResource::map($notification_type)),
            // Eventos con sus disparadores y variables: el formulario de una alerta nueva los necesita
            'events' => NotificationEvent::get()->map(fn ($event) => [
                'id' => $event->id,
                'name' => $event->name,
                'settings' => [
                    'key' => $event->settings['key'],
                    'label' => $event->settings['label'],
                    'variables' => $event->settings['variables'] ?? [],
                    'triggers' => collect($event->settings['triggers'] ?? [])->map(fn ($trigger) => [
                        'key' => $trigger['key'],
                        'label' => $trigger['label'],
                        'fields' => $trigger['fields'] ?? [],
                        'variables' => $trigger['variables'] ?? [],
                        'parameters' => $trigger['parameters'] ?? [],
                    ])->all(),
                ],
            ]),
            'model_types' => $this->getModelTypesFromNotifications(),
            'formats' => NotificationService::formats(),
            'meta' => [
                'pagination' => $this->paginationMeta(),
            ],
        ];
    }

    protected function paginationMeta()
    {
        return [
            'total' => $this->total(),
            'count' => $this->count(),
            'per_page' => $this->perPage(),
            'current_page' => $this->currentPage(),
            'total_pages' => $this->lastPage(),
        ];
    }
}
