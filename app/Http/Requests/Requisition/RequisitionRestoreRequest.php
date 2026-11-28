<?php

namespace App\Http\Requests\Requisition;

use App\Models\Requisition;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class RequisitionRestoreRequest extends FormRequest
{
    private ?Requisition $requisition = null;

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
            'id' => ['required', 'exists:requisitions,id'],
        ];
    }

    public function requisition(): ?Requisition
    {
        return $this->requisition ??= Requisition::withTrashed()->find($this->route('id'));
    }

    /** Solo quien la creó y mientras esté pendiente. */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $requisition = $this->requisition();

            if (!$requisition || $validator->errors()->has('id')) {
                return;
            }

            if ((int) $requisition->user_created?->id !== (int) $this->user()->id) {
                $validator->errors()->add('id', 'Solo quien creó la solicitud puede reactivarla.');
            } elseif ($requisition->status !== Requisition::PENDING) {
                $validator->errors()->add('id', "La solicitud ya está en gestión ({$requisition->status}): no se puede reactivar.");
            }
        });
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'exists' => 'No hay ningún registro.'
        ];
    }

    public function attributes(): array
    {
        return [
            'id' => 'Identificador de la solicitud'
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['id' => $this->route('id')]);
    }
}
