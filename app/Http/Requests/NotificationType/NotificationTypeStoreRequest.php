<?php

namespace App\Http\Requests\NotificationType;

use App\Models\NotificationEvent;
use App\Models\NotificationType;
use App\Services\NotificationService;
use App\Traits\ModelTypes;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Crear una alerta (tipo de notificación) dentro de un evento, como en Kanri: el disparador, sus condiciones (una opción
 * por cada campo del disparador), los parámetros numéricos que declare, ícono, color, título, mensaje con variables y
 * destinatarios por modelo (roles, áreas o usuarios) y/o quien creó el registro.
 */
class NotificationTypeStoreRequest extends FormRequest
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
            'name' => ['required', 'uppercase', 'string', 'min:4', 'max:100', 'unique:subitems,name,NULL,id,item_id,' . NotificationType::ITEM_ID],
            'description' => ['nullable', 'uppercase', 'string', 'max:255'],
            'settings' => ['required', 'array'],
            'settings.event' => ['required', 'string'],
            'settings.trigger' => ['required', 'string'],
            'settings.conditions' => ['nullable', 'array'],
            'settings.conditions.*.field' => ['required', 'string'],
            'settings.conditions.*.operator' => ['required', 'in:=,!='],
            'settings.conditions.*.value' => ['required', 'string'],
            ...$this->settingsRules(),
        ];
    }

    /** Reglas de lo que se puede editar (las comparte la actualización). */
    protected function settingsRules(): array
    {
        return [
            'settings.parameters' => ['nullable', 'array'],
            'settings.icon' => ['required', 'string', 'regex:/^cil[A-Z][A-Za-z0-9]{1,39}$/'],
            'settings.color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'settings.title' => ['required', 'string', 'max:120', 'regex:/^\p{Lu}[^\p{Lu}]*$/u'],
            'settings.message' => ['required', 'string', 'max:5000'],
            'settings.notify_creator' => ['nullable', 'boolean'],
            'settings.recipients' => ['nullable', 'array'],
            'settings.recipients.*.model_type' => ['required', 'string', 'distinct', 'in:' . implode(',', array_column($this->getModelTypesFromNotifications(), 'model'))],
            'settings.recipients.*.model_ids' => ['required', 'array', 'min:1'],
            'settings.recipients.*.model_ids.*' => ['required', 'integer', 'min:1'],
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if ($validator->errors()->has('settings.event') || $validator->errors()->has('settings.trigger')) {
                return;
            }

            $event = NotificationEvent::key((string) $this->input('settings.event'))->first();

            if (!$event) {
                $validator->errors()->add('settings.event', 'El evento no existe.');

                return;
            }

            $trigger = $event->trigger($this->input('settings.trigger'));

            if (!$trigger) {
                $validator->errors()->add('settings.trigger', 'El disparador no existe en este evento.');

                return;
            }

            // Cada campo del disparador lleva una opción
            $conditions = [];

            foreach ($this->input('settings.conditions', []) ?? [] as $index => $condition) {
                if (!isset($condition['field'], $condition['value'])) {
                    continue;
                }

                $field = collect($trigger['fields'] ?? [])->firstWhere('key', $condition['field']);

                if (!$field) {
                    $validator->errors()->add("settings.conditions.$index.field", 'El campo no existe en este disparador.');

                    continue;
                }

                $values = array_map(fn ($option) => (string) ($option['value'] ?? $option), $field['options'] ?? []);

                if (!in_array($condition['value'], $values, true)) {
                    $validator->errors()->add("settings.conditions.$index.value", 'El valor no es una opción del campo.');
                }

                $conditions[] = $condition['field'] . '=' . $condition['value'];
            }

            $given_fields = collect($this->input('settings.conditions', []) ?? [])->pluck('field')->all();

            foreach ($trigger['fields'] ?? [] as $field) {
                if (!in_array($field['key'], $given_fields, true)) {
                    $validator->errors()->add('settings.conditions', 'Seleccione una opción.');

                    break;
                }
            }

            sort($conditions);

            $parameters = $this->validateParameters($validator, $trigger);
            $this->validateRecipients($validator);
            $this->validateMessage($validator, array_merge($event->settings['variables'] ?? [], $trigger['variables'] ?? []));

            // Cada alerta es única: el mismo disparador con las mismas condiciones, el título y el mensaje no se repiten. Un
            // disparador con opciones admite varias alertas mientras cada una use una opción distinta
            foreach (NotificationType::get() as $alert) {
                $alert_conditions = collect($alert->settings['conditions'] ?? [])->map(fn ($condition) => $condition['field'] . '=' . $condition['value'])->sort()->values()->all();

                if (($alert->settings['event'] ?? null) === $event->settings['key'] && ($alert->settings['trigger'] ?? null) === $trigger['key'] && $alert_conditions === $conditions && $this->parametersOf($alert) === $parameters) {
                    $validator->errors()->add('settings.trigger', 'Ya existe una alerta con este disparador y esta opción.');

                    if ($conditions !== []) {
                        $validator->errors()->add('settings.conditions', 'Ya existe una alerta con esta opción para este disparador.');
                    }
                }
            }

            $this->validateUnique($validator);
        });
    }

    /**
     * Parámetros numéricos que declara el disparador (por ejemplo días): son obligatorios. Devuelve los valores ordenados.
     */
    protected function validateParameters($validator, ?array $trigger): array
    {
        $parameters = [];

        foreach ($trigger['parameters'] ?? [] as $parameter) {
            $value = $this->input('settings.parameters.' . $parameter['key']);
            $minimum = $parameter['min'] ?? 1;

            if (!is_numeric($value) || (int) $value != $value || (int) $value < $minimum) {
                $validator->errors()->add('settings.parameters.' . $parameter['key'], 'Indique ' . mb_strtolower($parameter['label']) . " (mínimo {$minimum}).");

                continue;
            }

            $parameters[$parameter['key']] = (int) $value;
        }

        ksort($parameters);

        return $parameters;
    }

    /** Al menos un destinatario (o avisar a quien creó el registro) y que los registros elegidos existan. */
    protected function validateRecipients($validator): void
    {
        $recipients = $this->input('settings.recipients', []) ?? [];

        if ($recipients === [] && !$this->boolean('settings.notify_creator')) {
            $validator->errors()->add('settings.recipients', 'Agregue al menos un destinatario.');
        }

        $model_types = array_column($this->getModelTypesFromNotifications(), 'model');

        foreach ($recipients as $index => $recipient) {
            if (!in_array($recipient['model_type'] ?? null, $model_types, true) || !is_array($recipient['model_ids'] ?? null)) {
                continue;
            }

            $ids = array_values(array_unique($recipient['model_ids']));
            $query = $recipient['model_type']::query();

            if (in_array(SoftDeletes::class, class_uses_recursive($recipient['model_type']))) {
                $query->withTrashed();
            }

            if ($query->whereKey($ids)->count() !== count($ids)) {
                $validator->errors()->add("settings.recipients.$index.model_ids", 'Alguno de los registros elegidos no existe.');
            }
        }
    }

    /** Cada variable del mensaje existe en el disparador y su formato corresponde a su tipo de dato; el mensaje no va vacío. */
    protected function validateMessage($validator, array $variables): void
    {
        $fields = app(NotificationService::class)->fields($variables);
        $formats = collect(NotificationService::formats())->map(fn ($options) => array_column($options, 'value'));
        $html = (string) $this->input('settings.message');

        preg_match_all('/<span\b[^>]*data-variable="([^"]*)"[^>]*>/', $html, $matches, PREG_SET_ORDER);

        foreach ($matches as [$tag, $key]) {
            if (!isset($fields[$key])) {
                $validator->errors()->add('settings.message', 'El mensaje usa una variable que no existe para este disparador.');

                break;
            }

            if (preg_match('/data-format="([^"]*)"/', $tag, $format) && !in_array($format[1], $fields[$key]['formats'] ?? $formats[$fields[$key]['type']] ?? [], true)) {
                $validator->errors()->add('settings.message', 'El mensaje usa un formato que no corresponde al tipo de dato de una variable.');

                break;
            }
        }

        if (!$validator->errors()->has('settings.message') && trim(html_entity_decode(strip_tags($html))) === '' && $matches === []) {
            $validator->errors()->add('settings.message', 'Escriba el mensaje.');
        }
    }

    /** El título y el mensaje no se repiten en otra alerta. */
    protected function validateUnique($validator, ?int $except = null): void
    {
        $normalize = fn ($text) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $text)));
        $title = $normalize($this->input('settings.title'));
        $message = $normalize(html_entity_decode(strip_tags(app(NotificationService::class)->clean((string) $this->input('settings.message')))));

        foreach (NotificationType::when($except, fn ($query) => $query->where('id', '!=', $except))->get() as $alert) {
            if ($title !== '' && $normalize($alert->settings['title'] ?? '') === $title) {
                $validator->errors()->add('settings.title', 'Ya existe una alerta con este título.');
            }

            if ($message !== '' && $normalize(html_entity_decode(strip_tags($alert->settings['message'] ?? ''))) === $message) {
                $validator->errors()->add('settings.message', 'Ya existe una alerta con este mensaje.');
            }
        }
    }

    private function parametersOf(NotificationType $alert): array
    {
        $parameters = array_map('intval', (array) ($alert->settings['parameters'] ?? []));
        ksort($parameters);

        return $parameters;
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'string' => 'El campo debe ser texto.',
            'max' => 'El campo permite máximo :max caracteres.',
            'min' => 'El campo requiere mínimo :min caracteres.',
            'unique' => 'El valor ya está registrado.',
            'uppercase' => 'El campo debe estar en mayúsculas.',
            'array' => 'El campo debe ser una lista.',
            'in' => 'El valor no es válido.',
            'boolean' => 'Deber ser verdadero o falso.',
            'integer' => 'El campo debe ser un número entero.',
            'settings.icon.regex' => 'El icono no es válido.',
            'settings.color.regex' => 'Debe ser un color en formato #RRGGBB.',
            'settings.title.regex' => 'El título debe empezar con mayúscula y el resto ir en minúsculas.',
            'settings.recipients.*.model_type.distinct' => 'Este modelo ya está en otra fila de destinatarios.',
            'settings.recipients.*.model_ids.min' => 'Seleccione al menos un registro.',
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'Nombre',
            'description' => 'Descripción',
            'settings' => 'Configuración',
            'settings.event' => 'Evento',
            'settings.trigger' => 'Disparador',
            'settings.conditions' => 'Condiciones',
            'settings.conditions.*.field' => 'Campo de la condición',
            'settings.conditions.*.operator' => 'Operador de la condición',
            'settings.conditions.*.value' => 'Valor de la condición',
            'settings.parameters' => 'Parámetros',
            'settings.icon' => 'Icono',
            'settings.color' => 'Color',
            'settings.title' => 'Título',
            'settings.message' => 'Mensaje',
            'settings.notify_creator' => 'Avisar a quien creó el registro',
            'settings.recipients' => 'Destinatarios',
            'settings.recipients.*.model_type' => 'Modelo del destinatario',
            'settings.recipients.*.model_ids' => 'Registros del destinatario',
            'settings.recipients.*.model_ids.*' => 'Registro del destinatario',
        ];
    }
}
