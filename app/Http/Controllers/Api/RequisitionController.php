<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Requisition\RequisitionAllRequest;
use App\Http\Requests\Requisition\RequisitionDeleteRequest;
use App\Http\Requests\Requisition\RequisitionFindRequest;
use App\Http\Requests\Requisition\RequisitionOptionsRequest;
use App\Http\Requests\Requisition\RequisitionRestoreRequest;
use App\Http\Requests\Requisition\RequisitionStatusRequest;
use App\Http\Requests\Requisition\RequisitionStoreRequest;
use App\Http\Requests\Requisition\RequisitionUpdateRequest;
use App\Http\Resources\Requisition\RequisitionCollection;
use App\Http\Resources\Requisition\RequisitionResource;
use App\Models\Requisition;
use App\Traits\ModelTypes;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * @OA\Tag(
 *     name="Requisitions - Requisitions",
 *     description="Solicitudes de cualquier tipo. Sin requisitions.view_all cada quien ve y gestiona solo las suyas; con él se ven las de todos."
 * )
 *
 * @OA\Schema(
 *     schema="Requisition",
 *     type="object",
 *     @OA\Property(property="id", type="integer", example=1),
 *     @OA\Property(property="request_type_id", type="integer", example=120),
 *     @OA\Property(property="user_id", type="integer", example=42),
 *     @OA\Property(property="date", type="string", format="date", example="2026-11-23"),
 *     @OA\Property(property="status", type="string", enum={"pending","in_review","approved","in_process","completed","rejected"}, example="pending"),
 *     @OA\Property(property="status_label", type="string", example="Pendiente"),
 *     @OA\Property(property="next_statuses", type="array", @OA\Items(type="object", @OA\Property(property="status", type="string", example="in_review"), @OA\Property(property="label", type="string", example="En revisión"))),
 *     @OA\Property(property="observation", type="string", nullable=true, example="Urgente para la apertura"),
 *     @OA\Property(property="status_observation", type="string", nullable=true, example=null),
 *     @OA\Property(property="data", type="object", example={"store_id":{"id":3,"name":"ALEGRA"},"usage":"IMPRESO","piece_types":{"AFICHE","PENDÓN"}}),
 *     @OA\Property(property="fields", type="array", @OA\Items(ref="#/components/schemas/RequestTypeField")),
 *     @OA\Property(property="request_type", type="object", @OA\Property(property="id", type="integer", example=120), @OA\Property(property="name", type="string", example="PIEZAS GRÁFICAS PARA TIENDAS")),
 *     @OA\Property(property="user", type="object", @OA\Property(property="id", type="integer", example=42), @OA\Property(property="username", type="string", example="lider.tiendas"), @OA\Property(property="name", type="string", example="Líder Tiendas")),
 *     @OA\Property(property="created_at", type="string", example="2026-11-23 10:00:00"),
 *     @OA\Property(property="updated_at", type="string", example="2026-11-23 10:00:00"),
 *     @OA\Property(property="deleted_at", type="string", nullable=true, example=null)
 * )
 */
class RequisitionController extends Controller
{
    use ApiMessage, ApiResponser, ModelTypes;

    /**
     * @OA\Get(
     *     path="/requisitions/all",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Listar solicitudes",
     *     description="Permiso: requisitions.all (solo las propias). Con requisitions.view_all, las de todos (mine=1 vuelve a mostrar solo las propias).",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="search", in="query", required=false, @OA\Schema(type="string", example="alegra")),
     *     @OA\Parameter(name="column", in="query", required=false, @OA\Schema(type="string", enum={"id","date","status","request_type_id","user_id","created_at","updated_at","deleted_at"})),
     *     @OA\Parameter(name="dir", in="query", required=false, @OA\Schema(type="string", enum={"asc","desc"})),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=10)),
     *     @OA\Parameter(name="with_trashed", in="query", required=false, @OA\Schema(type="boolean", example=false)),
     *     @OA\Parameter(name="request_type_id", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="status", in="query", required=false, @OA\Schema(type="string", enum={"pending","in_review","approved","in_process","completed","rejected"})),
     *     @OA\Parameter(name="user_id", in="query", required=false, @OA\Schema(type="integer")),
     *     @OA\Parameter(name="date_start", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="date_end", in="query", required=false, @OA\Schema(type="string", format="date")),
     *     @OA\Parameter(name="mine", in="query", required=false, @OA\Schema(type="boolean")),
     *     @OA\Response(response=200, description="Lista cargada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object",
     *             @OA\Property(property="requisitions", type="array", @OA\Items(ref="#/components/schemas/Requisition")),
     *             @OA\Property(property="meta", type="object")
     *         ),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse")),
     *     @OA\Response(response=500, description="Error del servidor", @OA\JsonContent(ref="#/components/schemas/ServerErrorResponse"))
     * )
     */
    public function all(RequisitionAllRequest $request)
    {
        try {
            $requisitions = Requisition::with(['requestType', 'user.employee.person'])
                ->visibleTo(Auth::user())
                ->when($request->boolean('mine'), fn ($query) => $query->where('user_id', Auth::id()))
                ->when($request->filled('search'), fn ($query) => $query->search($request->input('search')))
                ->when($request->filled('request_type_id'), fn ($query) => $query->where('request_type_id', $request->integer('request_type_id')))
                ->when($request->filled('status'), fn ($query) => $query->where('status', $request->input('status')))
                ->when($request->filled('user_id'), fn ($query) => $query->where('user_id', $request->integer('user_id')))
                ->when($request->filled('date_start'), fn ($query) => $query->whereDate('date', '>=', $request->input('date_start')))
                ->when($request->filled('date_end'), fn ($query) => $query->whereDate('date', '<=', $request->input('date_end')))
                ->when($request->boolean('with_trashed'), fn ($query) => $query->withTrashed())
                ->when($request->filled('column') && $request->filled('dir'), fn ($query) => $query->orderBy($request->input('column'), $request->input('dir')), fn ($query) => $query->latest('id'));

            $requisitions = $requisitions->paginate($request->integer('per_page', max(1, $requisitions->count())));

            return $this->successResponse(new RequisitionCollection($requisitions), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Get(
     *     path="/requisitions/find/{id}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Obtener una solicitud",
     *     description="Permiso: requisitions.find. Sin requisitions.view_all solo se encuentran las propias.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=1)),
     *     @OA\Response(response=200, description="Solicitud cargada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="requisition", ref="#/components/schemas/Requisition")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=404, description="No existe o no es tuya"),
     *     @OA\Response(response=422, description="Identificador no registrado"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function find(RequisitionFindRequest $request, $id)
    {
        try {
            $requisition = Requisition::with(['requestType', 'user.employee.person'])->visibleTo(Auth::user())->withTrashed()->findOrFail($id);

            return $this->successResponse(new RequisitionResource($requisition), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Get(
     *     path="/requisitions/options/{model}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Opciones de un modelo para un campo selectdinamic",
     *     description="Permiso: requisitions.store o requisitions.update. En tiendas solo llegan las asignadas al usuario (todas si tiene acceso a todas). Paginadas (per_page máx. 50) y filtradas por search.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="model", in="path", required=true, @OA\Schema(type="string", enum={"stores","suppliers","areas","categories","trademarks","collections","colors","sizes","products"})),
     *     @OA\Parameter(name="search", in="query", required=false, @OA\Schema(type="string", example="ale")),
     *     @OA\Parameter(name="page", in="query", required=false, @OA\Schema(type="integer", example=1)),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=20)),
     *     @OA\Response(response=200, description="Opciones", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="options", type="array", @OA\Items(type="object", @OA\Property(property="id", type="integer", example=5), @OA\Property(property="name", type="string", example="ALEGRA")))),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Modelo no válido"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function options(RequisitionOptionsRequest $request, string $model)
    {
        try {
            return $this->successResponse(['options' => $this->modelTypeOptions($model, Auth::user(), $request->input('search'), $request->integer('page', 1), $request->integer('per_page', 20))], $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Post(
     *     path="/requisitions/store",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Crear una solicitud",
     *     description="Permiso: requisitions.store. La fecha, el usuario (el logueado) y el estado (Pendiente) los pone el sistema. data lleva las respuestas a los campos del tipo, validadas con su estructura. Si el tipo tiene campos de archivo se envía como multipart/form-data con data[clave][]=archivo.",
     *     security={{"sanctum":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"request_type_id"},
     *         @OA\Property(property="request_type_id", type="integer", example=120),
     *         @OA\Property(property="observation", type="string", example="Urgente para la apertura"),
     *         @OA\Property(property="data", type="object", example={"store_id":3,"usage":"IMPRESO","piece_types":{"AFICHE"},"valid_from":"2026-12-01"})
     *     )),
     *     @OA\Response(response=201, description="Solicitud creada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="requisition", ref="#/components/schemas/Requisition")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Error de validación (campos del tipo, tienda no asignada, tipo inactivo)"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function store(RequisitionStoreRequest $request)
    {
        try {
            $requisition = DB::transaction(function () use ($request) {
                $requisition = new Requisition();
                $requisition->request_type_id = $request->integer('request_type_id');
                $requisition->user_id = Auth::id();
                $requisition->date = now()->toDateString();
                $requisition->status = 'pending';
                $requisition->observation = $request->input('observation');
                $requisition->data = $request->answers();
                $requisition->fields = $request->fieldsSnapshot();
                $requisition->save();

                return $requisition;
            });

            return $this->successResponse(new RequisitionResource($requisition->load(['requestType', 'user.employee.person'])), $this->getMessage('Success'), 201);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($request->uploadedFiles());
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Put(
     *     path="/requisitions/update/{id}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Editar una solicitud",
     *     description="Permiso: requisitions.update. Solo quien la creó y mientras esté Pendiente. El tipo no cambia. Con archivos: multipart (POST con _method=PUT); los nuevos se agregan y remove_files[clave][]=ruta quita los ya subidos.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=1)),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         @OA\Property(property="observation", type="string", example="Cambié las medidas"),
     *         @OA\Property(property="data", type="object", example={"store_id":3,"usage":"AMBOS"})
     *     )),
     *     @OA\Response(response=200, description="Solicitud editada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="requisition", ref="#/components/schemas/Requisition")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Error de validación (no es tuya o ya está en gestión)"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function update(RequisitionUpdateRequest $request, $id)
    {
        try {
            $requisition = DB::transaction(function () use ($request) {
                $requisition = $request->requisition();
                $requisition->observation = $request->input('observation');
                $requisition->data = $request->answers();
                $requisition->save();

                return $requisition;
            });

            // Archivos que se quitaron al editar: se borran del disco ya guardada la solicitud
            Storage::disk('public')->delete($request->removedFiles());

            return $this->successResponse(new RequisitionResource($requisition->load(['requestType', 'user.employee.person'])), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($request->uploadedFiles());
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Put(
     *     path="/requisitions/status/{id}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Cambiar el estado de una solicitud (gestión)",
     *     description="Permiso: requisitions.manage (y ver la solicitud: requisitions.view_all). Nadie gestiona una solicitud que creó. 409 si cambió de estado mientras tanto. Pendiente → En revisión / Rechazada; En revisión → Aprobada / Rechazada / Pendiente; Aprobada → En proceso / Rechazada; En proceso → Completada; Rechazada → Pendiente. Rechazar exige el motivo.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=1)),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"status"},
     *         @OA\Property(property="status", type="string", enum={"pending","in_review","approved","in_process","completed","rejected"}, example="in_review"),
     *         @OA\Property(property="status_observation", type="string", example="Se revisa con diseño")
     *     )),
     *     @OA\Response(response=200, description="Estado cambiado", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="requisition", ref="#/components/schemas/Requisition")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=404, description="No existe o no la puedes ver"),
     *     @OA\Response(response=422, description="Cambio de estado no permitido o falta el motivo"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function status(RequisitionStatusRequest $request, $id)
    {
        try {
            $requisition = DB::transaction(function () use ($request, $id) {
                $requisition = Requisition::visibleTo(Auth::user())->lockForUpdate()->findOrFail($id);

                // Se vuelve a revisar ya bloqueada: otro cambio simultáneo pudo moverla de estado
                if (!in_array($request->input('status'), Requisition::TRANSITIONS[$requisition->status] ?? [], true)) {
                    throw new \DomainException('La solicitud cambió de estado mientras la gestionabas (' . Requisition::STATUSES[$requisition->status] . '). Recarga e intenta de nuevo.');
                }

                $requisition->status = $request->input('status');
                $requisition->status_observation = $request->input('status_observation');
                $requisition->save();

                return $requisition;
            });

            return $this->successResponse(new RequisitionResource($requisition->load(['requestType', 'user.employee.person'])), $this->getMessage('Success'), 200);
        } catch (\DomainException $e) {
            return $this->errorResponse(['message' => $e->getMessage(), 'error' => 'Conflict'], 409);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Delete(
     *     path="/requisitions/delete/{id}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Anular (inactivar) una solicitud",
     *     description="Permiso: requisitions.delete. Solo quien la creó y mientras esté Pendiente.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=1)),
     *     @OA\Response(response=200, description="Solicitud anulada"),
     *     @OA\Response(response=422, description="No es tuya o ya está en gestión"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function delete(RequisitionDeleteRequest $request, $id)
    {
        try {
            $requisition = Requisition::findOrFail($id);

            if ($failure = $this->ownPending($requisition, 'anular')) {
                return $failure;
            }

            $requisition->delete();

            return $this->successResponse(new RequisitionResource($requisition->load(['requestType', 'user.employee.person'])), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Patch(
     *     path="/requisitions/restore/{id}",
     *     tags={"Requisitions - Requisitions"},
     *     summary="Reactivar una solicitud anulada",
     *     description="Permiso: requisitions.restore. Solo quien la creó.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=1)),
     *     @OA\Response(response=200, description="Solicitud reactivada"),
     *     @OA\Response(response=422, description="No es tuya"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function restore(RequisitionRestoreRequest $request, $id)
    {
        try {
            $requisition = Requisition::withTrashed()->findOrFail($id);

            if ($failure = $this->ownPending($requisition, 'reactivar')) {
                return $failure;
            }

            $requisition->restore();

            return $this->successResponse(new RequisitionResource($requisition->load(['requestType', 'user.employee.person'])), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /** Anular y reactivar: solo quien creó la solicitud y mientras esté pendiente. */
    private function ownPending(Requisition $requisition, string $action)
    {
        if ((int) $requisition->user_id !== (int) Auth::id()) {
            return $this->errorResponse(['message' => "Solo quien creó la solicitud puede {$action}la.", 'error' => 'Forbidden'], 422);
        }

        if ($requisition->status !== 'pending') {
            return $this->errorResponse(['message' => 'La solicitud ya está en gestión (' . Requisition::STATUSES[$requisition->status] . "): no se puede {$action}.", 'error' => 'Unprocessable'], 422);
        }

        return null;
    }
}
