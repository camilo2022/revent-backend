<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\NotificationType\NotificationTypeAllRequest;
use App\Http\Requests\NotificationType\NotificationTypeDeleteRequest;
use App\Http\Requests\NotificationType\NotificationTypeFindRequest;
use App\Http\Requests\NotificationType\NotificationTypeRestoreRequest;
use App\Http\Requests\NotificationType\NotificationTypeStoreRequest;
use App\Http\Requests\NotificationType\NotificationTypeUpdateRequest;
use App\Http\Resources\NotificationType\NotificationTypeCollection;
use App\Http\Resources\NotificationType\NotificationTypeResource;
use App\Models\NotificationEvent;
use App\Models\NotificationType;
use App\Services\NotificationService;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;
use App\Traits\ModelTypes;
use Illuminate\Support\Facades\DB;

/**
 * @OA\Tag(
 *     name="Notifications - Notification types",
 *     description="Alertas de notificación (como en Kanri): cada una pertenece a un evento (por ejemplo la solicitud) y a un disparador (creación, cambio de estado), con sus condiciones, ícono, color, mensaje con variables y destinatarios."
 * )
 *
 * @OA\Schema(
 *     schema="NotificationType",
 *     type="object",
 *     @OA\Property(property="id", type="integer", example=230),
 *     @OA\Property(property="item_id", type="integer", example=20),
 *     @OA\Property(property="name", type="string", example="SOLICITUD CREADA"),
 *     @OA\Property(property="description", type="string", nullable=true, example="SE CREA UNA SOLICITUD NUEVA"),
 *     @OA\Property(
 *         property="settings",
 *         type="object",
 *         description="event y trigger: evento y disparador. conditions: [{field, operator (= o !=), value}], vacía = siempre. icon: ícono de CoreUI (cilBell). color: #RRGGBB. title y message: el aviso; message es el HTML del editor con las variables como span[data-variable] (data-format opcional). recipients: [{model_type}]; los registros elegidos van como relaciones en model_has_subitems. notify_creator: también le llega a quien creó el registro. exclude_actor y active.",
 *         example={"event": "requisition", "trigger": "created", "conditions": {}, "icon": "cilNotes", "color": "#0D9488", "title": "Nueva solicitud", "message": "<p>Nueva solicitud N° <span data-variable=""requisition_id"" class=""var-chip"">N°</span></p>", "recipients": {{"model_type": "App\Models\Permission"}}, "notify_creator": false, "exclude_actor": false, "active": true}
 *     ),
 *     @OA\Property(property="event", type="object", example={"key": "requisition", "label": "SOLICITUD"}),
 *     @OA\Property(property="trigger", type="object", example={"key": "created", "label": "Creación de la solicitud"}),
 *     @OA\Property(property="created_at", type="string", example="2026-12-04 10:00:00"),
 *     @OA\Property(property="updated_at", type="string", example="2026-12-04 10:00:00"),
 *     @OA\Property(property="deleted_at", type="string", nullable=true, example=null)
 * )
 */
class NotificationTypeController extends Controller
{
    use ApiMessage, ApiResponser, ModelTypes;

    /**
     * @OA\Get(
     *     path="/notification_types/all",
     *     tags={"Notifications - Notification types"},
     *     summary="Listar las alertas de notificación",
     *     description="Permiso: notification_types.all. Trae también los eventos con sus disparadores y variables (events), los modelos de destinatario (model_types) y los formatos de las variables (formats).",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="search", in="query", required=false, @OA\Schema(type="string", example="solicitud")),
     *     @OA\Parameter(name="column", in="query", required=false, @OA\Schema(type="string", enum={"id","name","description","created_at","updated_at","deleted_at"})),
     *     @OA\Parameter(name="dir", in="query", required=false, @OA\Schema(type="string", enum={"asc","desc"})),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=10)),
     *     @OA\Parameter(name="with_trashed", in="query", required=false, @OA\Schema(type="boolean", example=true)),
     *     @OA\Response(response=200, description="Lista cargada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object",
     *             @OA\Property(property="notification_types", type="array", @OA\Items(ref="#/components/schemas/NotificationType")),
     *             @OA\Property(property="events", type="array", @OA\Items(type="object")),
     *             @OA\Property(property="model_types", type="object"),
     *             @OA\Property(property="formats", type="object"),
     *             @OA\Property(property="meta", type="object")
     *         ),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function all(NotificationTypeAllRequest $request)
    {
        try {
            $notification_types = NotificationType::with(['item'])
                ->when($request->filled('search'), function ($query) use ($request) {
                    return $query->search($request->input('search'));
                })
                ->when($request->boolean('with_trashed'), function ($query) {
                    return $query->withTrashed();
                })
                ->when($request->filled('column') && $request->filled('dir'), function ($query) use ($request) {
                    return $query->orderBy($request->input('column'), $request->input('dir'));
                });

            $notification_types = $notification_types->paginate($request->integer('per_page', $notification_types->count()));

            return $this->successResponse(
                new NotificationTypeCollection($notification_types),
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
     * @OA\Get(
     *     path="/notification_types/find/{id}",
     *     tags={"Notifications - Notification types"},
     *     summary="Obtener una alerta",
     *     description="Permiso: notification_types.find o notification_types.update. Trae sus variables, los destinatarios elegidos agrupados por modelo, los modelos de destinatario y los formatos.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=230)),
     *     @OA\Response(response=200, description="Alerta cargada"),
     *     @OA\Response(response=422, description="Identificador no registrado"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function find(NotificationTypeFindRequest $request, $id)
    {
        try {
            $notification_type = NotificationType::with(['item'])
                ->withTrashed()
                ->findOrFail($id);

            return $this->successResponse(
                new NotificationTypeResource($notification_type),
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
     * @OA\Post(
     *     path="/notification_types/store",
     *     tags={"Notifications - Notification types"},
     *     summary="Crear una alerta de notificación",
     *     description="Permiso: notification_types.store. Crea una alerta dentro de un evento: el disparador, una opción por cada campo del disparador (condiciones), el ícono, el color, el título, el mensaje con variables y los destinatarios por modelo (roles, áreas, usuarios) y/o quien creó el registro. Nace activa. El HTML del mensaje se limpia antes de guardarse.",
     *     security={{"sanctum":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"name","settings"},
     *         @OA\Property(property="name", type="string", example="SOLICITUD RECHAZADA"),
     *         @OA\Property(property="description", type="string", nullable=true, example="UNA SOLICITUD PASA A RECHAZADO"),
     *         @OA\Property(property="settings", type="object",
     *             @OA\Property(property="event", type="string", example="requisition"),
     *             @OA\Property(property="trigger", type="string", example="status_change"),
     *             @OA\Property(property="conditions", type="array", @OA\Items(type="object", @OA\Property(property="field", type="string", example="status"), @OA\Property(property="operator", type="string", example="="), @OA\Property(property="value", type="string", example="Rechazado"))),
     *             @OA\Property(property="icon", type="string", example="cilBan"),
     *             @OA\Property(property="color", type="string", example="#DC2626"),
     *             @OA\Property(property="title", type="string", example="Solicitud rechazada"),
     *             @OA\Property(property="message", type="string", example="<p>Tu solicitud fue rechazada.</p>"),
     *             @OA\Property(property="notify_creator", type="boolean", example=true),
     *             @OA\Property(property="recipients", type="array", @OA\Items(type="object", @OA\Property(property="model_type", type="string", example="App\Models\Permission"), @OA\Property(property="model_ids", type="array", @OA\Items(type="integer"), example={12})))
     *         )
     *     )),
     *     @OA\Response(response=201, description="Alerta creada"),
     *     @OA\Response(response=422, description="Error de validación"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function store(NotificationTypeStoreRequest $request)
    {
        try {
            DB::beginTransaction();

            $notification_type = new NotificationType();
            $notification_type->name = $request->input('name');
            $notification_type->description = $request->input('description');
            $notification_type->settings = [
                'event' => $request->input('settings.event'),
                'trigger' => $request->input('settings.trigger'),
                'conditions' => collect($request->input('settings.conditions', []) ?? [])->map(fn ($condition) => [
                    'field' => $condition['field'],
                    'operator' => $condition['operator'],
                    'value' => $condition['value'],
                ])->values()->all(),
                'icon' => $request->input('settings.icon'),
                'color' => $request->input('settings.color'),
                'title' => $request->input('settings.title'),
                'message' => app(NotificationService::class)->clean($request->input('settings.message')),
                'recipients' => $this->recipientTypes($request),
                'notify_creator' => $request->boolean('settings.notify_creator'),
                'exclude_actor' => false,
                'active' => true,
                ...$this->parameters($notification_type, $request),
            ];
            $notification_type->save();

            $this->syncRecipients($notification_type, $request);

            DB::commit();

            return $this->successResponse(
                new NotificationTypeResource($notification_type),
                $this->getMessage('Success'),
                201
            );
        } catch (\Throwable $e) {
            DB::rollBack();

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
     *     path="/notification_types/update/{id}",
     *     tags={"Notifications - Notification types"},
     *     summary="Configurar una alerta",
     *     description="Permiso: notification_types.update. Edita ícono, color, título, mensaje, parámetros, si avisa a quien creó el registro y los destinatarios (un modelo que no se envía queda sin registros). El nombre, la descripción, el evento, el disparador y las condiciones no se editan.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=230)),
     *     @OA\Response(response=200, description="Alerta configurada"),
     *     @OA\Response(response=422, description="Error de validación"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function update(NotificationTypeUpdateRequest $request, $id)
    {
        try {
            DB::beginTransaction();

            $notification_type = NotificationType::withTrashed()->findOrFail($id);
            $settings = $notification_type->settings ?? [];

            $settings['icon'] = $request->input('settings.icon');
            $settings['color'] = $request->input('settings.color');
            $settings['title'] = $request->input('settings.title');
            $settings['message'] = app(NotificationService::class)->clean($request->input('settings.message'));
            $settings['recipients'] = $this->recipientTypes($request);
            $settings['notify_creator'] = $request->boolean('settings.notify_creator');

            $notification_type->settings = [...$settings, ...$this->parameters($notification_type, $request)];
            $notification_type->save();

            $this->syncRecipients($notification_type, $request);

            DB::commit();

            return $this->successResponse(
                new NotificationTypeResource($notification_type),
                $this->getMessage('Success'),
                200
            );
        } catch (\Throwable $e) {
            DB::rollBack();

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
     * @OA\Delete(
     *     path="/notification_types/delete/{id}",
     *     tags={"Notifications - Notification types"},
     *     summary="Inactivar una alerta",
     *     description="Permiso: notification_types.delete. Una alerta inactiva deja de enviar avisos.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=230)),
     *     @OA\Response(response=200, description="Alerta inactivada"),
     *     @OA\Response(response=422, description="No existe o ya está inactiva"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function delete(NotificationTypeDeleteRequest $request, $id)
    {
        try {
            $notification_type = NotificationType::findOrFail($id);
            $notification_type->delete();

            return $this->successResponse(
                new NotificationTypeResource($notification_type),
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
     * @OA\Patch(
     *     path="/notification_types/restore/{id}",
     *     tags={"Notifications - Notification types"},
     *     summary="Reactivar una alerta",
     *     description="Permiso: notification_types.restore.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=230)),
     *     @OA\Response(response=200, description="Alerta reactivada"),
     *     @OA\Response(response=422, description="No existe"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function restore(NotificationTypeRestoreRequest $request, $id)
    {
        try {
            $notification_type = NotificationType::withTrashed()->findOrFail($id);
            $notification_type->restore();

            return $this->successResponse(
                new NotificationTypeResource($notification_type),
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

    /** Modelos de destinatario que quedan en settings.recipients (los registros van como relaciones). */
    private function recipientTypes($request): array
    {
        return collect($request->input('settings.recipients', []) ?? [])
            ->map(fn ($recipient) => ['model_type' => $recipient['model_type']])
            ->values()
            ->all();
    }

    /** Registros elegidos de cada modelo, en model_has_subitems (un modelo que no viene queda sin registros). */
    private function syncRecipients(NotificationType $notification_type, $request): void
    {
        $ids = collect($request->input('settings.recipients', []) ?? [])->mapWithKeys(fn ($recipient) => [
            $recipient['model_type'] => array_map('intval', array_values(array_unique($recipient['model_ids']))),
        ])->all();

        foreach ($this->getModelTypesFromNotifications() as $config) {
            $notification_type->related($config['model'])->sync($ids[$config['model']] ?? []);
        }
    }

    /** Parámetros numéricos que declara el disparador (por ejemplo días), tomados del request ya validado. */
    private function parameters(NotificationType $notification_type, $request): array
    {
        $trigger = $notification_type->exists
            ? $notification_type->notificationTrigger()
            : NotificationEvent::key($request->input('settings.event'))->first()?->trigger($request->input('settings.trigger'));

        $parameters = collect($trigger['parameters'] ?? [])->mapWithKeys(fn ($parameter) => [$parameter['key'] => $request->integer('settings.parameters.' . $parameter['key'])])->all();

        return $parameters ? ['parameters' => $parameters] : [];
    }
}
