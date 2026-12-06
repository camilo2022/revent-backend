<?php

namespace App\Http\Resources\NotificationType;

use App\Models\User;
use App\Services\NotificationService;
use App\Traits\ModelTypes;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationTypeResource extends JsonResource
{
    use ModelTypes;

    public static function map($notification_type): array
    {
        $event = $notification_type->notificationEvent();
        $trigger = $notification_type->notificationTrigger();

        return [
            'id' => $notification_type->id,
            'item_id' => $notification_type->item_id,
            'name' => $notification_type->name,
            'description' => $notification_type->description,
            'settings' => $notification_type->settings,
            'event' => $event ? ['key' => $event->settings['key'], 'label' => $event->settings['label']] : null,
            'trigger' => $trigger ? ['key' => $trigger['key'], 'label' => $trigger['label'], 'fields' => $trigger['fields'] ?? [], 'parameters' => $trigger['parameters'] ?? []] : null,
            'created_at' => self::formatDate($notification_type->created_at),
            'updated_at' => self::formatDate($notification_type->updated_at),
            'deleted_at' => self::formatDate($notification_type->deleted_at),
            'item' => $notification_type->relationLoaded('item') ? $notification_type->item : null,
        ];
    }

    public function toArray($request)
    {
        // Registros elegidos como destinatarios, agrupados por modelo (incluidos los inactivos)
        $recipients = collect($this->getModelTypesFromNotifications())
            ->mapWithKeys(function ($config, $key) {
                $query = $this->related($config['model']);

                if (in_array(SoftDeletes::class, class_uses_recursive($config['model']))) {
                    $query->withTrashed();
                }

                return [$key => ($config['model'] === User::class ? $query->with(['employee' => ['person']]) : $query)->get()];
            })
            ->all();

        return [
            'notification_type' => [
                ...self::map($this->resource),
                'settings' => [...($this->settings ?? []), 'variables' => $this->resolvedVariables()],
                'recipients' => $recipients,
            ],
            'model_types' => $this->getModelTypesFromNotifications(),
            'formats' => NotificationService::formats(),
        ];
    }

    protected static function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
