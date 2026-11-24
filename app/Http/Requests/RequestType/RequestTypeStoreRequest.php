<?php

namespace App\Http\Requests\RequestType;

use App\Models\RequestType;
use App\Traits\ModelTypes;
use Carbon\Carbon;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Crear un tipo de solicitud: nombre, descripción y su formulario en settings.form (misma forma que Kanri).
 * Cada campo: field (inglés, snake_case, único), label (mayúsculas, única), type, rules (required, min:, max:, regex:,
 * after:, before:), options (select), model (selectdinamic, de ModelTypes), cardinality (single|multiple), section y help.
 */
class RequestTypeStoreRequest extends FormRequest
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
            'name' => ['required', 'uppercase', 'string', 'min:4', 'max:80', 'unique:subitems,name,NULL,id,item_id,' . RequestType::ITEM_ID],
            ...$this->formRules(),
        ];
    }

    /** Reglas del formulario (las comparte la actualización). */
    protected function formRules(): array
    {
        return [
            'description' => ['required', 'string', 'max:255'],
            'settings' => ['required', 'array'],
            'settings.form' => ['required', 'list', 'min:1', 'max:60'],
            'settings.form.*' => ['array'],
            'settings.form.*.field' => ['required', 'string', 'max:40', 'regex:/^[a-z]+(_[a-z]+)*$/'],
            'settings.form.*.label' => ['required', 'string', 'uppercase', 'max:120'],
            'settings.form.*.type' => ['required', 'string', 'in:' . implode(',', array_keys(RequestType::FIELD_TYPES))],
            'settings.form.*.rules' => ['nullable', 'list'],
            'settings.form.*.rules.*' => ['string', 'max:255'],
            'settings.form.*.options' => ['nullable', 'list'],
            'settings.form.*.options.*' => ['required', 'string', 'max:100'],
            'settings.form.*.model' => ['nullable', 'string', 'in:' . implode(',', array_keys($this->getModelTypes()))],
            'settings.form.*.cardinality' => ['nullable', 'in:single,multiple'],
            'settings.form.*.section' => ['nullable', 'string', 'max:120'],
            'settings.form.*.help' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            $seenFields = [];
            $seenLabels = [];

            $form = $this->input('settings.form');

            if (!is_array($form) || !array_is_list($form)) {
                return;
            }

            foreach ($form as $i => $field) {
                if (!is_array($field)) {
                    continue;
                }

                $base = "settings.form.$i";
                $type = $field['type'] ?? null;
                $list = is_array($field['rules'] ?? null) ? array_filter($field['rules'], 'is_string') : [];
                $rules = $this->ruleValues($list);

                // Cada regla una sola vez; required sin valor
                if (count($rules) !== count($list)) {
                    $validator->errors()->add("$base.rules", 'Hay reglas repetidas.');
                }

                if (isset($rules['required']) && $rules['required'] !== true) {
                    $validator->errors()->add("$base.rules.required", 'La regla required no lleva valor.');
                }

                // Nombre del campo y nombre visible únicos dentro del formulario
                foreach (['field' => &$seenFields, 'label' => &$seenLabels] as $key => &$seen) {
                    $value = (string) ($field[$key] ?? '');

                    if ($value !== '' && isset($seen[$value])) {
                        $validator->errors()->add("$base.$key", $key === 'field' ? 'El nombre del campo ya ha sido tomado.' : 'El nombre visible del campo ya ha sido tomado.');
                    }

                    $seen[$value] = true;
                }
                unset($seen);

                // Solo las reglas que admite el tipo
                foreach (array_keys($rules) as $rule) {
                    if ($rule !== 'required' && !in_array($rule, RequestType::RULES_BY_TYPE[$type] ?? [], true)) {
                        $validator->errors()->add("$base.rules.$rule", 'Esta regla no aplica a este tipo de campo.');
                    }
                }

                if (in_array($type, ['text', 'textarea', 'number'], true)) {
                    foreach (['min', 'max'] as $limit) {
                        if (isset($rules[$limit]) && (!is_numeric($rules[$limit]) || $rules[$limit] < 0)) {
                            $validator->errors()->add("$base.rules.$limit", 'Debe ser un número positivo.');
                        }
                    }

                    if (isset($rules['min'], $rules['max']) && is_numeric($rules['min']) && is_numeric($rules['max']) && $rules['min'] > $rules['max']) {
                        $validator->errors()->add("$base.rules.min", 'El mínimo no puede ser mayor al máximo.');
                    }

                    // Tope del tipo: texto corto 255 caracteres, área de texto 5000
                    $cap = ['text' => 255, 'textarea' => 5000][$type] ?? null;

                    if ($cap && isset($rules['max']) && is_numeric($rules['max']) && $rules['max'] > $cap) {
                        $validator->errors()->add("$base.rules.max", "Máximo $cap caracteres en este tipo de campo.");
                    }

                    if (isset($rules['regex']) && @preg_match($rules['regex'], '') === false) {
                        $validator->errors()->add("$base.rules.regex", 'Debe ser una expresión regular válida, con delimitadores (por ejemplo /^[A-Z]+$/).');
                    }
                }

                if (in_array($type, ['date', 'datetime'], true)) {
                    $format = $type === 'date' ? 'Y-m-d' : 'Y-m-d H:i';
                    $dates = [];

                    foreach (['after', 'before'] as $limit) {
                        if (!isset($rules[$limit])) {
                            continue;
                        }

                        $date = Carbon::canBeCreatedFromFormat($rules[$limit], $format) ? Carbon::createFromFormat($format, $rules[$limit]) : null;

                        if (!$date || $date->format($format) !== $rules[$limit]) {
                            $validator->errors()->add("$base.rules.$limit", "Debe ser una fecha válida ($format).");
                        } else {
                            $dates[$limit] = $date;
                        }
                    }

                    if (isset($dates['after'], $dates['before']) && $dates['after']->gte($dates['before'])) {
                        $validator->errors()->add("$base.rules.after", 'La fecha de inicio no puede ser mayor o igual que la fecha de fin.');
                    }
                }

                $options = is_array($field['options'] ?? null) ? array_values(array_filter(array_map(fn ($o) => trim((string) $o), $field['options']), fn ($o) => $o !== '')) : [];

                if ($type === 'select' && !$options) {
                    $validator->errors()->add("$base.options", 'Escribe al menos una opción.');
                }

                if ($type === 'select' && count($options) !== count(array_unique(array_map('mb_strtoupper', $options)))) {
                    $validator->errors()->add("$base.options", 'Hay opciones repetidas.');
                }

                if ($type === 'selectdinamic' && empty($field['model'])) {
                    $validator->errors()->add("$base.model", 'Elige el modelo con el que se relaciona.');
                }
            }
        });
    }

    /** ["required", "max:50"] => ['required' => true, 'max' => '50'] */
    protected function ruleValues(array $rules): array
    {
        $values = [];

        foreach ($rules as $rule) {
            [$name, $value] = array_pad(explode(':', (string) $rule, 2), 2, true);
            $values[$name] = $value;
        }

        return $values;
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
            'list' => 'El campo debe ser una lista.',
            'in' => 'El valor no es válido.',
            'settings.form.min' => 'El tipo de solicitud debe tener al menos un campo.',
            'settings.form.max' => 'El tipo de solicitud permite máximo :max campos.',
            'settings.form.*.field.regex' => 'Formato inválido. Solo letras minúsculas y guiones bajos (_), en inglés (por ejemplo store_id).',
        ];
    }

    public function attributes(): array
    {
        $attributes = [];

        $form = $this->input('settings.form');

        foreach (is_array($form) && array_is_list($form) ? $form : [] as $i => $field) {
            $n = $i + 1;
            $attributes["settings.form.$i.field"] = "Campo n° $n: nombre";
            $attributes["settings.form.$i.label"] = "Campo n° $n: etiqueta";
            $attributes["settings.form.$i.type"] = "Campo n° $n: tipo de dato";
            $attributes["settings.form.$i.rules"] = "Campo n° $n: reglas";
            $attributes["settings.form.$i.options"] = "Campo n° $n: opciones";
            $attributes["settings.form.$i.model"] = "Campo n° $n: modelo";
            $attributes["settings.form.$i.cardinality"] = "Campo n° $n: cantidad";
            $attributes["settings.form.$i.section"] = "Campo n° $n: sección";
            $attributes["settings.form.$i.help"] = "Campo n° $n: ayuda";
        }

        return [
            'name' => 'Nombre',
            'description' => 'Descripción',
            'settings' => 'Configuración',
            'settings.form' => 'Formulario de la solicitud',
            ...$attributes,
        ];
    }

    /** Deja cada campo limpio: solo sus claves, las reglas que admite su tipo y el in: de los select armado con las opciones. */
    protected function passedValidation()
    {
        $form = array_map(function (array $field) {
            $type = $field['type'];
            $rules = array_values(array_filter($field['rules'] ?? [], function ($rule) use ($type) {
                $name = explode(':', (string) $rule, 2)[0];

                return $name === 'required' || in_array($name, RequestType::RULES_BY_TYPE[$type], true);
            }));
            $options = $type === 'select' ? array_values(array_filter(array_map('trim', $field['options'] ?? []), fn ($o) => $o !== '')) : null;

            return array_filter([
                'field' => $field['field'],
                'label' => $field['label'],
                'type' => $type,
                'rules' => $rules,
                'options' => $options,
                'model' => $type === 'selectdinamic' ? $field['model'] : null,
                'cardinality' => in_array($type, RequestType::WITH_CARDINALITY, true) ? ($field['cardinality'] ?? 'single') : null,
                'section' => $field['section'] ?? null,
                'help' => $field['help'] ?? null,
            ], fn ($value) => $value !== null);
        }, $this->input('settings.form'));

        $this->merge(['settings' => ['form' => $form]]);
    }
}
