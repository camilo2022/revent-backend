<?php

namespace App\Support\NotificationEvents\Requisition;

use App\Models\Requisition;
use App\Support\NotificationEvents\NotificationEventHandler;

abstract class RequisitionEventHandler extends NotificationEventHandler
{
    /** Pantalla de la solicitud en el frontend: abre su detalle. */
    public const PATH = '/requisitions?show=%d';

    protected function requisition(array $photo): ?Requisition
    {
        return Requisition::withTrashed()
            ->with(['requestType', 'user_created.employee.person', 'user_created.employee.position.area'])
            ->find($photo['id']);
    }

    /**
     * Contexto común de las alertas de la solicitud: la solicitud con su tipo, quien la creó (auditoría) y quien hizo la acción.
     */
    protected function requisitionContext(Requisition $requisition, array $photo): array
    {
        $actor = $this->actor($photo);

        return [
            'requisition' => [
                'id' => $requisition->id,
                'date' => $requisition->date,
                'status' => $requisition->status,
                'observation' => $requisition->observation,
                'status_observation' => $requisition->status_observation,
                'created_at' => $requisition->created_at,
                'request_type' => $requisition->requestType,
            ],
            // Al crearla, la auditoría puede no estar escrita todavía: quien la crea es quien hizo la acción
            'creator' => $this->person($requisition->user_created) ?? ($photo['observer'] === 'created' ? $actor : null),
            'user' => $actor,
        ];
    }

    protected function result(Requisition $requisition, array $photo, array $values = [], array $context = []): array
    {
        $context = $this->requisitionContext($requisition, $photo) + $context;

        return [
            'root' => $requisition,
            'values' => $values,
            'context' => $context,
            'path' => sprintf(self::PATH, $requisition->id),
            'creator_id' => $context['creator']['id'] ?? null,
        ];
    }
}
