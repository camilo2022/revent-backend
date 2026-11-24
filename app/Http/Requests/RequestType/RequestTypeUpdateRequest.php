<?php

namespace App\Http\Requests\RequestType;

use App\Models\RequestType;

/** Editar un tipo de solicitud: las mismas reglas de la creación; el nombre es único sin contar el mismo tipo. */
class RequestTypeUpdateRequest extends RequestTypeStoreRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'exists:subitems,id,item_id,' . RequestType::ITEM_ID],
            'name' => ['required', 'uppercase', 'string', 'min:4', 'max:80', 'unique:subitems,name,' . $this->route('id') . ',id,item_id,' . RequestType::ITEM_ID],
            ...$this->formRules(),
        ];
    }

    public function messages(): array
    {
        return [...parent::messages(), 'exists' => 'No hay ningún registro.'];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'id' => 'Identificador del tipo de solicitud'];
    }

    protected function prepareForValidation()
    {
        $this->merge(['id' => $this->route('id')]);
    }
}
