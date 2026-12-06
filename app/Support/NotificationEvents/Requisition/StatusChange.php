<?php

namespace App\Support\NotificationEvents\Requisition;

/** Cambio de estado de una solicitud: el aviso es típicamente para quien la creó, con el estado anterior, el nuevo y quién lo cambió. */
class StatusChange extends RequisitionEventHandler
{
    public function resolve(array $photo): ?array
    {
        $requisition = $this->requisition($photo);

        if (!$requisition) {
            return null;
        }

        return $this->result($requisition, $photo, [
            'status' => $photo['changes']['status']['new'],
        ], [
            'change' => [
                'old' => $photo['changes']['status']['old'],
                'new' => $photo['changes']['status']['new'],
            ],
        ]);
    }
}
