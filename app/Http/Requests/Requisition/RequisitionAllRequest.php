<?php

namespace App\Http\Requests\Requisition;

use App\Models\RequestType;
use App\Models\Requisition;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Listar solicitudes: las propias, o todas con requisitions.view_all; con filtros por tipo, estado, usuario y fechas. */
class RequisitionAllRequest extends FormRequest
{
    protected function failedValidation(Validator $validator)
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Error de validación.',
            'attributes' => $this->attributes(),
            'errors' => $validator->errors()
        ], 422));
    }

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'per_page' => ['nullable', 'numeric'],
            'page' => ['nullable', 'numeric'],
            'search' => ['nullable', 'string'],
            'column' => ['nullable', 'string', 'in:id,date,status,request_type_id,user_id,created_at,updated_at,deleted_at'],
            'dir' => ['nullable', 'string', 'in:asc,desc'],
            'with_trashed' => ['required', 'boolean'],
            'request_type_id' => ['nullable', 'integer', 'exists:subitems,id,item_id,' . RequestType::ITEM_ID],
            'status' => ['nullable', 'string', 'in:' . implode(',', array_keys(Requisition::STATUSES))],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'date_start' => ['nullable', 'date_format:Y-m-d'],
            'date_end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_start'],
            'mine' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'string' => 'El campo debe ser texto.',
            'numeric' => 'El campo debe ser un número.',
            'integer' => 'El campo debe ser un número entero.',
            'in' => 'El valor no es válido. Permitidos: :values.',
            'boolean' => 'Deber ser verdadero o falso.',
            'exists' => 'No hay ningún registro.',
            'date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'after_or_equal' => 'La fecha final no puede ser anterior a la inicial.',
        ];
    }

    public function attributes(): array
    {
        return [
            'per_page' => 'Registros por pagina.',
            'page' => 'N° de pagina.',
            'search' => 'Filtro de Busqueda.',
            'column' => 'Columna a ordenar.',
            'dir' => 'Orden de datos.',
            'with_trashed' => 'Registros inactivos.',
            'request_type_id' => 'Tipo de solicitud',
            'status' => 'Estado',
            'user_id' => 'Creada por',
            'date_start' => 'Fecha inicial',
            'date_end' => 'Fecha final',
            'mine' => 'Solo mis solicitudes',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['with_trashed' => $this->boolean('with_trashed')]);
    }
}
