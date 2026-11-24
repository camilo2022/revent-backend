<?php

namespace App\Http\Resources\RequestType;

use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class RequestTypeResource extends JsonResource
{
    public static function map($type): array
    {
        return [
            'id' => $type->id,
            'item_id' => $type->item_id,
            'name' => $type->name,
            'description' => $type->description,
            'settings' => ['form' => $type->fields()],
            'fields_count' => count($type->fields()),
            'created_at' => self::formatDate($type->created_at),
            'updated_at' => self::formatDate($type->updated_at),
            'deleted_at' => self::formatDate($type->deleted_at),
            'item' => $type->relationLoaded('item') ? $type->item : null,
        ];
    }

    public function toArray($request)
    {
        return ['request_type' => self::map($this->resource)];
    }

    protected static function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
