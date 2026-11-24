<?php

namespace App\Http\Resources\Requisition;

use App\Models\Requisition;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class RequisitionResource extends JsonResource
{
    public static function map($requisition): array
    {
        $user = $requisition->user;
        $person = $user?->employee?->person;

        return [
            'id' => $requisition->id,
            'request_type_id' => $requisition->request_type_id,
            'user_id' => $requisition->user_id,
            'date' => $requisition->date?->format('Y-m-d'),
            'status' => $requisition->status,
            'status_label' => Requisition::STATUSES[$requisition->status] ?? $requisition->status,
            'next_statuses' => collect(Requisition::TRANSITIONS[$requisition->status] ?? [])
                ->map(fn ($status) => ['status' => $status, 'label' => Requisition::STATUSES[$status]])->values(),
            'observation' => $requisition->observation,
            'status_observation' => $requisition->status_observation,
            'data' => $requisition->data,
            'fields' => $requisition->fields,
            'created_at' => self::formatDate($requisition->created_at),
            'updated_at' => self::formatDate($requisition->updated_at),
            'deleted_at' => self::formatDate($requisition->deleted_at),
            'request_type' => $requisition->requestType ? ['id' => $requisition->requestType->id, 'name' => $requisition->requestType->name] : null,
            'user' => $user ? [
                'id' => $user->id,
                'username' => $user->username,
                'name' => $person ? trim("{$person->names} {$person->last_names}") : $user->username,
            ] : null,
        ];
    }

    public function toArray($request)
    {
        return ['requisition' => self::map($this->resource)];
    }

    protected static function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
