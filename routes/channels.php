<?php

use Illuminate\Support\Facades\Broadcast;

// Canal privado de cada usuario: por aquí llegan sus notificaciones nuevas y leídas (eventos NotificationSent y NotificationRead)
Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});
