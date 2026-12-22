<?php

namespace App\Services\Siigo;

/**
 * Siigo no entregó la información completa (error de su servidor o consulta rechazada tras reintentar).
 * Quien la recibe no debe mostrar datos a medias: avisa al usuario y le ofrece reintentar.
 */
class SiigoIncompleteDataException extends \DomainException
{
    public const MESSAGE = 'Siigo está colapsado y no pudo traer la información completa. Para no mostrarte datos a medias no se cargó nada: ¿quieres reintentar?';

    public function __construct(string $detail = '')
    {
        parent::__construct(self::MESSAGE . ($detail !== '' ? " ({$detail})" : ''));
    }
}
