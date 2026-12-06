<?php

namespace App\Http\Resources\Notification;

use App\Models\Notification;
use Illuminate\Http\Resources\Json\ResourceCollection;

class NotificationCollection extends ResourceCollection
{
    public function toArray($request)
    {
        return [
            'notifications' => $this->collection->map(fn ($notification) => NotificationResource::map($notification)),
            'meta' => [
                'pagination' => $this->paginationMeta(),
                // Sin leer del usuario, sin importar la página (el número de la campana)
                'unread' => Notification::where('user_id', $request->user()->id)
                    ->where('status', Notification::SENT)
                    ->whereNull('read_at')
                    ->count(),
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
