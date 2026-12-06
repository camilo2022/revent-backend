<?php

namespace App\Support\NotificationEvents;

use App\Models\User;

abstract class NotificationEventHandler
{
    /**
     * Con la foto del cambio devuelve la raíz del evento (el registro al que se refieren las alertas), los valores de los
     * `fields` del disparador (para las condiciones), el contexto de las variables del mensaje, la pantalla a la que lleva
     * (path) y quien creó el registro (creator_id); `null` si el registro ya no existe.
     *
     * @return array{root: \Illuminate\Database\Eloquent\Model, values: array, context: array, path: ?string, creator_id: ?int}|null
     */
    abstract public function resolve(array $photo): ?array;

    /** Quien hizo la acción, con su persona, cargo y área para las variables. */
    protected function actor(array $photo): ?array
    {
        return $this->person($photo['actor_id'] ? User::withTrashed()->with(['employee' => ['person', 'position' => ['area']]])->find($photo['actor_id']) : null);
    }

    /** Usuario para las variables: usuario, nombre completo (o el usuario si no tiene persona) y su empleado. */
    protected function person(?User $user): ?array
    {
        if (!$user) {
            return null;
        }

        $person = $user->employee?->person;

        return [
            'id' => $user->id,
            'username' => $user->username,
            'name' => $person ? trim("{$person->names} {$person->last_names}") : $user->username,
            'employee' => $user->employee,
        ];
    }
}
