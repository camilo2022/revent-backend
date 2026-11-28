<?php

namespace App\Http\Resources\Requisition;

use App\Models\Requisition;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Resources\Json\JsonResource;

class RequisitionResource extends JsonResource
{
    public static function map($requisition): array
    {
        return [
            'id' => $requisition->id,
            'request_type_id' => $requisition->request_type_id,
            'date' => $requisition->date?->format('Y-m-d'),
            'status' => $requisition->status,
            'next_statuses' => Requisition::TRANSITIONS[$requisition->status] ?? [],
            'observation' => $requisition->observation,
            'status_observation' => $requisition->status_observation,
            'data' => $requisition->data,
            'fields' => $requisition->fields,
            'created_at' => self::formatDate($requisition->created_at),
            'updated_at' => self::formatDate($requisition->updated_at),
            'deleted_at' => self::formatDate($requisition->deleted_at),
            'request_type' => $requisition->requestType ? ['id' => $requisition->requestType->id, 'name' => $requisition->requestType->name] : null,
            // Quien la creó y el último que la actualizó, desde la auditoría
            'user_created' => self::user($requisition->user_created),
            'user_updated' => self::user($requisition->user_updated),
        ];
    }

    public function toArray($request)
    {
        return ['requisition' => self::map($this->resource)];
    }

    protected static function user(?User $user): ?array
    {
        if (!$user) return null;

        $person = $user->employee?->person;

        return ['id' => $user->id, 'username' => $user->username, 'name' => $person ? trim("{$person->names} {$person->last_names}") : $user->username];
    }

    protected static function formatDate($date)
    {
        return $date ? Carbon::parse($date)->format('Y-m-d H:i:s') : null;
    }
}
