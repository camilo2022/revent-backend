<?php

namespace App\Http\Requests\NotificationType;

use App\Models\NotificationType;

/**
 * Configurar una alerta, como en Kanri: ícono, color, título, mensaje, parámetros y destinatarios. El nombre, la
 * descripción, el evento, el disparador y sus condiciones no se editan.
 */
class NotificationTypeUpdateRequest extends NotificationTypeStoreRequest
{
    public function rules(): array
    {
        return [
            'id' => ['required', 'exists:subitems,id,item_id,' . NotificationType::ITEM_ID],
            'settings' => ['required', 'array'],
            ...$this->settingsRules(),
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $notification_type = NotificationType::find($this->route('id'));

            if (!$notification_type || $validator->errors()->isNotEmpty()) {
                return;
            }

            $this->validateParameters($validator, $notification_type->notificationTrigger());
            $this->validateRecipients($validator);
            $this->validateMessage($validator, $notification_type->resolvedVariables());
            $this->validateUnique($validator, $notification_type->id);
        });
    }

    public function messages(): array
    {
        return [...parent::messages(), 'exists' => 'No hay ningún registro.'];
    }

    public function attributes(): array
    {
        return [...parent::attributes(), 'id' => 'Identificador del tipo de notificación'];
    }

    protected function prepareForValidation()
    {
        $this->merge(['id' => $this->route('id')]);
    }
}
