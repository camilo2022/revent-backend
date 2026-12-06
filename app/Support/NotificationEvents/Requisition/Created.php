<?php

namespace App\Support\NotificationEvents\Requisition;

/** Solicitud nueva: el aviso es típicamente para quienes la gestionan (requisitions.manage). */
class Created extends RequisitionEventHandler
{
    public function resolve(array $photo): ?array
    {
        $requisition = $this->requisition($photo);

        if (!$requisition) {
            return null;
        }

        return $this->result($requisition, $photo);
    }
}
