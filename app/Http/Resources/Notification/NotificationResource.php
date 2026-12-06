<?php

namespace App\Http\Resources\Notification;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class NotificationResource extends JsonResource
{
    public static function map($notification): array
    {
        return [
            'id' => $notification->id,
            'notification_type_id' => $notification->notification_type_id,
            'user_id' => $notification->user_id,
            'title' => $notification->title,
            'message' => $notification->message,
            'path' => $notification->path,
            'model_type' => $notification->model_type,
            'model_id' => $notification->model_id,
            'status' => $notification->status,
            'sent_at' => self::formatDate($notification->sent_at),
            'read_at' => self::formatDate($notification->read_at),
            'created_at' => self::formatDate($notification->created_at),
            'updated_at' => self::formatDate($notification->updated_at),
            // Solo lo que pinta la campana: nombre, ícono y color
            'notification_type' => $notification->notification_type ? [
                'id' => $notification->notification_type->id,
                'name' => $notification->notification_type->name,
                'settings' => [
                    'icon' => $notification->notification_type->settings['icon'] ?? null,
                    'color' => $notification->notification_type->settings['color'] ?? null,
                ],
            ] : null,
        ];
    }

    public function toArray($request)
    {
        return ['notification' => self::map($this->resource)];
    }

    protected static function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
