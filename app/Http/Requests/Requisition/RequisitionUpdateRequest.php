<?php

namespace App\Http\Requests\Requisition;

use App\Models\Requisition;
use Illuminate\Validation\Validator;

/**
 * Editar una solicitud: solo quien la creó y mientras esté pendiente. El tipo no cambia; las respuestas se validan con la
 * copia de campos que se guardó al crearla.
 */
class RequisitionUpdateRequest extends RequisitionStoreRequest
{
    private ?Requisition $requisition = null;

    private ?array $originalData = null;

    public function rules(): array
    {
        return [
            'id' => ['required', 'exists:requisitions,id,deleted_at,NULL'],
            ...$this->commonRules(),
        ];
    }

    protected function fields(): array
    {
        return $this->requisition()?->fields ?? [];
    }

    /** Respuestas antes de editar (copia: el controlador cambia la solicitud antes de borrar los archivos quitados). */
    protected function currentData(): array
    {
        return $this->originalData ??= $this->requisition()?->data ?? [];
    }

    public function requisition(): ?Requisition
    {
        return $this->requisition ??= Requisition::find($this->route('id'));
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $requisition = $this->requisition();

            if (!$requisition || $validator->errors()->has('id')) {
                return;
            }

            if ((int) $requisition->user_id !== (int) $this->user()->id) {
                $validator->errors()->add('id', 'Solo quien creó la solicitud puede editarla.');
            } elseif ($requisition->status !== 'pending') {
                $validator->errors()->add('id', 'La solicitud ya está en gestión (' . Requisition::STATUSES[$requisition->status] . '): no se puede editar.');
            }
        }];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'exists' => 'No hay ningún registro.'];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'id' => 'Identificador de la solicitud'];
    }

    protected function prepareForValidation()
    {
        $this->merge(['id' => $this->route('id')]);
    }
}
