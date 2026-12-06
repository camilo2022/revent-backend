<?php

namespace App\Http\Controllers\Api;

use App\Events\NotificationRead;
use App\Http\Controllers\Controller;
use App\Http\Requests\Notification\NotificationAllRequest;
use App\Http\Requests\Notification\NotificationUpdateAllRequest;
use App\Http\Requests\Notification\NotificationUpdateRequest;
use App\Http\Resources\Notification\NotificationCollection;
use App\Http\Resources\Notification\NotificationResource;
use App\Models\Notification;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;

/**
 * @OA\Tag(
 *     name="Notifications - Notifications",
 *     description="Notificaciones del usuario autenticado (la campana). Solo se ven las propias."
 * )
 *
 * @OA\Schema(
 *     schema="Notification",
 *     type="object",
 *     @OA\Property(property="id", type="integer", example=15),
 *     @OA\Property(property="notification_type_id", type="integer", example=230),
 *     @OA\Property(property="user_id", type="integer", example=3),
 *     @OA\Property(property="title", type="string", example="Nueva solicitud"),
 *     @OA\Property(property="message", type="string", description="HTML ya armado, con los valores de las variables escapados.", example="<p>Nueva solicitud N° 12 de PIEZAS GRÁFICAS, creada por Ana Pérez.</p>"),
 *     @OA\Property(property="path", type="string", nullable=true, description="Pantalla a la que lleva.", example="/requisitions?show=12"),
 *     @OA\Property(property="model_type", type="string", nullable=true, example="App\Models\Requisition"),
 *     @OA\Property(property="model_id", type="integer", nullable=true, example=12),
 *     @OA\Property(property="status", type="string", enum={"Pendiente","Enviada","Fallida"}, example="Enviada"),
 *     @OA\Property(property="sent_at", type="string", nullable=true, example="2026-12-04 09:15:00"),
 *     @OA\Property(property="read_at", type="string", nullable=true, example=null),
 *     @OA\Property(property="created_at", type="string", example="2026-12-04 09:15:00"),
 *     @OA\Property(property="notification_type", type="object", example={"id": 230, "name": "SOLICITUD CREADA", "settings": {"icon": "cilNotes", "color": "#0D9488"}})
 * )
 */
class NotificationController extends Controller
{
    use ApiMessage, ApiResponser;

    /**
     * @OA\Get(
     *     path="/notifications/all",
     *     tags={"Notifications - Notifications"},
     *     summary="Listar mis notificaciones",
     *     description="Solo las enviadas al usuario autenticado, de la más reciente a la más antigua, 10 por página por defecto. meta.unread trae el total sin leer (el número de la campana). unread=1 deja solo las sin leer.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=10)),
     *     @OA\Parameter(name="page", in="query", required=false, @OA\Schema(type="integer", example=1)),
     *     @OA\Parameter(name="unread", in="query", required=false, @OA\Schema(type="boolean", example=false)),
     *     @OA\Response(response=200, description="Notificaciones cargadas", @OA\JsonContent(
     *         @OA\Property(property="data", type="object",
     *             @OA\Property(property="notifications", type="array", @OA\Items(ref="#/components/schemas/Notification")),
     *             @OA\Property(property="meta", type="object", @OA\Property(property="unread", type="integer", example=4))
     *         ),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Parámetros inválidos"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function all(NotificationAllRequest $request)
    {
        try {
            $notifications = Notification::with(['notification_type'])
                ->where('user_id', $request->user()->id)
                ->where('status', Notification::SENT)
                ->when($request->boolean('unread'), function ($query) {
                    return $query->whereNull('read_at');
                })
                ->orderByDesc('created_at')
                ->orderByDesc('id');

            $notifications = $notifications->paginate($request->integer('per_page', 10));

            return $this->successResponse(
                new NotificationCollection($notifications),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->errorResponse(
                [
                    'message' => $this->getMessage(class_basename($e)),
                    'error' => $e->getMessage()
                ],
                $this->getCode(class_basename($e))
            );
        }
    }

    /**
     * @OA\Put(
     *     path="/notifications/update/{id}",
     *     tags={"Notifications - Notifications"},
     *     summary="Marcar una notificación como leída",
     *     description="Solo las del propio usuario. Si ya estaba leída conserva su fecha de lectura.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=15)),
     *     @OA\Response(response=200, description="Notificación leída", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="notification", ref="#/components/schemas/Notification")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="No existe o no es tuya"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function update(NotificationUpdateRequest $request, $id)
    {
        try {
            $notification = Notification::with(['notification_type'])->findOrFail($id);

            if (!$notification->read_at) {
                $notification->read_at = now();
                $notification->save();

                NotificationRead::dispatch($notification->user_id, [$notification->id]);
            }

            return $this->successResponse(
                new NotificationResource($notification),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->errorResponse(
                [
                    'message' => $this->getMessage(class_basename($e)),
                    'error' => $e->getMessage()
                ],
                $this->getCode(class_basename($e))
            );
        }
    }

    /**
     * @OA\Put(
     *     path="/notifications/update_all",
     *     tags={"Notifications - Notifications"},
     *     summary="Marcar todas mis notificaciones como leídas",
     *     description="Marca las del usuario autenticado y devuelve la primera página ya actualizada.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=10)),
     *     @OA\Response(response=200, description="Notificaciones leídas"),
     *     @OA\Response(response=422, description="Parámetros inválidos"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function update_all(NotificationUpdateAllRequest $request)
    {
        try {
            Notification::where('user_id', $request->user()->id)
                ->where('status', Notification::SENT)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);

            NotificationRead::dispatch($request->user()->id, [], true);

            $notifications = Notification::with(['notification_type'])
                ->where('user_id', $request->user()->id)
                ->where('status', Notification::SENT)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->paginate($request->integer('per_page', 10));

            return $this->successResponse(
                new NotificationCollection($notifications),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            return $this->errorResponse(
                [
                    'message' => $this->getMessage(class_basename($e)),
                    'error' => $e->getMessage()
                ],
                $this->getCode(class_basename($e))
            );
        }
    }
}
