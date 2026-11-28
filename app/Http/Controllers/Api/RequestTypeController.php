<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\RequestType\RequestTypeAllRequest;
use App\Http\Requests\RequestType\RequestTypeDeleteRequest;
use App\Http\Requests\RequestType\RequestTypeFindRequest;
use App\Http\Requests\RequestType\RequestTypeRestoreRequest;
use App\Http\Requests\RequestType\RequestTypeStoreRequest;
use App\Http\Requests\RequestType\RequestTypeUpdateRequest;
use App\Http\Resources\RequestType\RequestTypeCollection;
use App\Http\Resources\RequestType\RequestTypeResource;
use App\Models\RequestType;
use App\Models\Requisition;
use App\Traits\ModelTypes;
use App\Traits\ApiMessage;
use App\Traits\ApiResponser;
use Illuminate\Support\Facades\DB;

/**
 * @OA\Tag(
 *     name="Requisitions - Request types",
 *     description="Tipos de solicitud: subítems del ítem «Tipos de solicitud» con su formulario en settings.form (misma forma que Kanri)"
 * )
 *
 * @OA\Schema(
 *     schema="RequestTypeField",
 *     type="object",
 *     required={"field","label","type"},
 *     @OA\Property(property="field", type="string", example="store_id", description="Nombre del campo en inglés (snake_case): clave con que se guarda la respuesta"),
 *     @OA\Property(property="label", type="string", example="CIUDAD Y TIENDA O CENTRO COMERCIAL", description="Nombre visible, en mayúsculas"),
 *     @OA\Property(property="type", type="string", enum={"text","textarea","number","date","datetime","boolean","select","selectdinamic","file"}, example="selectdinamic"),
 *     @OA\Property(property="rules", type="array", @OA\Items(type="string", example="required"), description="Reglas de Laravel: required, min:, max:, regex: (texto y número), after:, before: (fechas)"),
 *     @OA\Property(property="options", type="array", @OA\Items(type="string", example="DIGITAL"), description="Solo en select: opciones escritas a mano"),
 *     @OA\Property(property="model", type="string", enum={"stores","suppliers","areas","categories","trademarks","collections","colors","sizes","products"}, example="stores", description="Solo en selectdinamic: modelo relacionado (App\Traits\ModelTypes)"),
 *     @OA\Property(property="cardinality", type="string", enum={"single","multiple"}, example="single", description="Solo en select y selectdinamic"),
 *     @OA\Property(property="section", type="string", example="DATOS DE LA SOLICITUD"),
 *     @OA\Property(property="help", type="string", example="Solo aparecen las tiendas que tienes asignadas.")
 * )
 *
 * @OA\Schema(
 *     schema="RequestType",
 *     type="object",
 *     @OA\Property(property="id", type="integer", example=120),
 *     @OA\Property(property="item_id", type="integer", example=18),
 *     @OA\Property(property="name", type="string", example="PIEZAS GRÁFICAS PARA TIENDAS"),
 *     @OA\Property(property="description", type="string", example="Solicitud de piezas gráficas para tiendas"),
 *     @OA\Property(property="settings", type="object", @OA\Property(property="form", type="array", @OA\Items(ref="#/components/schemas/RequestTypeField"))),
 *     @OA\Property(property="fields_count", type="integer", example=16),
 *     @OA\Property(property="created_at", type="string", example="2026-11-23 10:00:00"),
 *     @OA\Property(property="updated_at", type="string", example="2026-11-23 10:00:00"),
 *     @OA\Property(property="deleted_at", type="string", nullable=true, example=null)
 * )
 */
class RequestTypeController extends Controller
{
    use ApiMessage, ApiResponser, ModelTypes;

    /**
     * @OA\Get(
     *     path="/request_types/all",
     *     tags={"Requisitions - Request types"},
     *     summary="Listar tipos de solicitud",
     *     description="Permiso: request_types.all, o requisitions.store / requisitions.update (para elegir el tipo al crear una solicitud).",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="search", in="query", required=false, @OA\Schema(type="string", example="piezas")),
     *     @OA\Parameter(name="column", in="query", required=false, @OA\Schema(type="string", enum={"id","name","description","created_at","updated_at","deleted_at"})),
     *     @OA\Parameter(name="dir", in="query", required=false, @OA\Schema(type="string", enum={"asc","desc"})),
     *     @OA\Parameter(name="per_page", in="query", required=false, @OA\Schema(type="integer", example=10)),
     *     @OA\Parameter(name="with_trashed", in="query", required=false, @OA\Schema(type="boolean", example=false)),
     *     @OA\Response(response=200, description="Lista cargada", @OA\JsonContent(
     *         @OA\Property(property="data", type="object",
     *             @OA\Property(property="request_types", type="array", @OA\Items(ref="#/components/schemas/RequestType")),
     *             @OA\Property(property="meta", type="object")
     *         ),
     *         @OA\Property(property="message", type="string", example="Operación completada con éxito."),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse")),
     *     @OA\Response(response=500, description="Error del servidor", @OA\JsonContent(ref="#/components/schemas/ServerErrorResponse"))
     * )
     */
    public function all(RequestTypeAllRequest $request)
    {
        try {
            $types = RequestType::with('item')
                ->when($request->filled('search'), fn ($query) => $query->search($request->input('search')))
                ->when($request->boolean('with_trashed'), fn ($query) => $query->withTrashed())
                ->when($request->filled('column') && $request->filled('dir'), fn ($query) => $query->orderBy($request->input('column'), $request->input('dir')));

            $types = $types->paginate($request->integer('per_page', max(1, $types->count())));

            return $this->successResponse(new RequestTypeCollection($types), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Get(
     *     path="/request_types/metadata",
     *     tags={"Requisitions - Request types"},
     *     summary="Tipos de campo, reglas por tipo, modelos relacionables y estados",
     *     description="Lo que necesita el formulario para armar un tipo de solicitud y mostrar los estados. Permiso: request_types.all o requisitions.all.",
     *     security={{"sanctum":{}}},
     *     @OA\Response(response=200, description="Metadatos", @OA\JsonContent(
     *         @OA\Property(property="data", type="object",
     *             @OA\Property(property="field_types", type="object", example={"text":"Texto corto","select":"Select estático (opciones definidas)","selectdinamic":"Select dinámico (de un modelo)"}),
     *             @OA\Property(property="rules_by_type", type="object", example={"text":{"min","max","regex"},"date":{"after","before"}}),
     *             @OA\Property(property="with_cardinality", type="array", @OA\Items(type="string", example="select")),
     *             @OA\Property(property="models", type="object", example={"stores":"Tiendas","suppliers":"Proveedores"}),
     *             @OA\Property(property="statuses", type="object", example={"pending":"Pendiente","in_review":"En revisión"})
     *         ),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function metadata()
    {
        return $this->successResponse([
            'field_types' => RequestType::FIELD_TYPES,
            'rules_by_type' => RequestType::RULES_BY_TYPE,
            'with_cardinality' => RequestType::WITH_CARDINALITY,
            'models' => array_map(fn ($model) => $model['label'], $this->getModelTypes()),
            'statuses' => Requisition::statuses(),
        ], $this->getMessage('Success'), 200);
    }

    /**
     * @OA\Get(
     *     path="/request_types/find/{id}",
     *     tags={"Requisitions - Request types"},
     *     summary="Obtener un tipo de solicitud con su estructura",
     *     description="Permiso: request_types.find, o requisitions.store / requisitions.update.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=120)),
     *     @OA\Response(response=200, description="Tipo cargado", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="request_type", ref="#/components/schemas/RequestType")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Identificador no registrado"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function find(RequestTypeFindRequest $request, $id)
    {
        try {
            $type = RequestType::with('item')->withTrashed()->findOrFail($id);

            return $this->successResponse(new RequestTypeResource($type), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Post(
     *     path="/request_types/store",
     *     tags={"Requisitions - Request types"},
     *     summary="Crear un tipo de solicitud",
     *     description="Permiso: request_types.store. El formulario va en settings.form (field, label, type, rules, options, model, cardinality, section, help).",
     *     security={{"sanctum":{}}},
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"name","description","settings"},
     *         @OA\Property(property="name", type="string", example="COMPRA DE INSUMOS", description="En mayúsculas, único"),
     *         @OA\Property(property="description", type="string", example="Solicitud de compra de insumos para tiendas"),
     *         @OA\Property(property="settings", type="object", @OA\Property(property="form", type="array", @OA\Items(ref="#/components/schemas/RequestTypeField")))
     *     )),
     *     @OA\Response(response=201, description="Tipo creado", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="request_type", ref="#/components/schemas/RequestType")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Error de validación (p. ej. clave repetida, opciones faltantes, catálogo inválido)"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function store(RequestTypeStoreRequest $request)
    {
        try {
            $type = DB::transaction(function () use ($request) {
                $type = new RequestType();
                $type->name = $request->input('name');
                $type->description = $request->input('description');
                $type->settings = $request->input('settings');
                $type->save();

                return $type;
            });

            return $this->successResponse(new RequestTypeResource($type), $this->getMessage('Success'), 201);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Put(
     *     path="/request_types/update/{id}",
     *     tags={"Requisitions - Request types"},
     *     summary="Editar un tipo de solicitud",
     *     description="Permiso: request_types.update. Las solicitudes ya creadas conservan la copia de los campos con que se llenaron.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=120)),
     *     @OA\RequestBody(required=true, @OA\JsonContent(
     *         required={"name","description","settings"},
     *         @OA\Property(property="name", type="string", example="PIEZAS GRÁFICAS PARA TIENDAS"),
     *         @OA\Property(property="description", type="string", example="Solicitud de piezas gráficas para tiendas"),
     *         @OA\Property(property="settings", type="object", @OA\Property(property="form", type="array", @OA\Items(ref="#/components/schemas/RequestTypeField")))
     *     )),
     *     @OA\Response(response=200, description="Tipo editado", @OA\JsonContent(
     *         @OA\Property(property="data", type="object", @OA\Property(property="request_type", ref="#/components/schemas/RequestType")),
     *         @OA\Property(property="message", type="string"),
     *         @OA\Property(property="error", type="boolean", example=false)
     *     )),
     *     @OA\Response(response=422, description="Error de validación"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function update(RequestTypeUpdateRequest $request, $id)
    {
        try {
            $type = DB::transaction(function () use ($request, $id) {
                $type = RequestType::findOrFail($id);
                $type->name = $request->input('name');
                $type->description = $request->input('description');
                $type->settings = $request->input('settings');
                $type->save();

                return $type;
            });

            return $this->successResponse(new RequestTypeResource($type), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Delete(
     *     path="/request_types/delete/{id}",
     *     tags={"Requisitions - Request types"},
     *     summary="Inactivar un tipo de solicitud",
     *     description="Permiso: request_types.delete. Ya no se pueden crear solicitudes de ese tipo; las existentes se conservan.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=120)),
     *     @OA\Response(response=200, description="Tipo inactivado"),
     *     @OA\Response(response=422, description="Identificador no registrado"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function delete(RequestTypeDeleteRequest $request, $id)
    {
        try {
            $type = RequestType::findOrFail($id);
            $type->delete();

            return $this->successResponse(new RequestTypeResource($type), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }

    /**
     * @OA\Patch(
     *     path="/request_types/restore/{id}",
     *     tags={"Requisitions - Request types"},
     *     summary="Activar un tipo de solicitud",
     *     description="Permiso: request_types.restore.",
     *     security={{"sanctum":{}}},
     *     @OA\Parameter(name="id", in="path", required=true, @OA\Schema(type="integer", example=120)),
     *     @OA\Response(response=200, description="Tipo activado"),
     *     @OA\Response(response=422, description="Identificador no registrado"),
     *     @OA\Response(response=401, description="No autenticado", @OA\JsonContent(ref="#/components/schemas/UnauthorizedResponse"))
     * )
     */
    public function restore(RequestTypeRestoreRequest $request, $id)
    {
        try {
            $type = RequestType::withTrashed()->findOrFail($id);
            $type->restore();

            return $this->successResponse(new RequestTypeResource($type), $this->getMessage('Success'), 200);
        } catch (\Throwable $e) {
            return $this->errorResponse(['message' => $this->getMessage(class_basename($e)), 'error' => $e->getMessage()], $this->getCode(class_basename($e)));
        }
    }
}
