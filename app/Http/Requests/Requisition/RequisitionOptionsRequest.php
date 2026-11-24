<?php

namespace App\Http\Requests\Requisition;

use App\Traits\ModelTypes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Opciones de un modelo para un campo selectdinamic (las tiendas, solo las asignadas al usuario). */
class RequisitionOptionsRequest extends FormRequest
{
    use ModelTypes;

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
            'model' => ['required', 'string', 'in:' . implode(',', array_keys($this->getModelTypes()))],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'string' => 'El campo debe ser texto.',
            'max' => 'El campo permite máximo :max caracteres.',
            'in' => 'El valor no es válido. Permitidos: :values.',
            'integer' => 'El campo debe ser un número entero.',
        ];
    }

    public function attributes(): array
    {
        return [
            'model' => 'Modelo',
            'search' => 'Filtro de Busqueda.',
            'page' => 'N° de pagina.',
            'per_page' => 'Registros por pagina.',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['model' => $this->route('model')]);
    }
}
