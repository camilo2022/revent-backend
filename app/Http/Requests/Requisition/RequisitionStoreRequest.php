<?php

namespace App\Http\Requests\Requisition;

use App\Models\RequestType;
use App\Traits\ModelTypes;
use Closure;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Crear una solicitud: el tipo (activo), la observación y las respuestas en data. Las reglas de data se arman con el
 * formulario del tipo (settings.form), como el dynamicRules de Kanri: cada campo aporta su tipo y sus propias reglas.
 */
class RequisitionStoreRequest extends FormRequest
{
    use ModelTypes;

    private ?array $fieldsCache = null;

    /** Rutas subidas en esta petición (si el guardado falla se borran). */
    private array $uploaded = [];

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
            'request_type_id' => ['required', 'integer', 'exists:subitems,id,item_id,' . RequestType::ITEM_ID . ',deleted_at,NULL'],
            ...$this->commonRules(),
        ];
    }

    /** Campos del formulario con los que se validan las respuestas. */
    protected function fields(): array
    {
        $id = $this->input('request_type_id');

        return $this->fieldsCache ??= (is_scalar($id) ? RequestType::find($id)?->fields() : null) ?? [];
    }

    protected function commonRules(): array
    {
        $rules = [
            'observation' => ['nullable', 'string', 'max:1000'],
            'data' => ['nullable', 'array'],
            'remove_files' => ['nullable', 'array'],
        ];

        foreach ($this->fields() as $field) {
            $key = "data.{$field['field']}";
            $own = array_values(array_filter($field['rules'] ?? [], fn ($rule) => $rule !== 'required'));
            $presence = RequestType::isRequired($field) ? 'required' : 'nullable';

            switch ($field['type']) {
                case 'text':
                case 'textarea':
                    // El máximo configurado reemplaza al de por defecto (texto corto 255, área de texto 5000)
                    $hasMax = (bool) array_filter($own, fn ($rule) => str_starts_with($rule, 'max:'));
                    $rules[$key] = [$presence, 'string', ...($hasMax ? [] : ['max:' . ($field['type'] === 'text' ? 255 : 5000)]), ...$own];
                    break;
                case 'number':
                    $rules[$key] = [$presence, 'numeric', ...$own];
                    break;
                case 'date':
                    $rules[$key] = [$presence, 'date_format:Y-m-d', ...$own];
                    break;
                case 'datetime':
                    $rules[$key] = [$presence, 'date', ...$own];
                    break;
                case 'boolean':
                    $rules[$key] = [$presence, 'boolean'];
                    break;
                case 'select':
                    $this->choiceRules($rules, $key, $field, Rule::in($field['options'] ?? []));
                    break;
                case 'selectdinamic':
                    $this->choiceRules($rules, $key, $field, $this->modelRule($field['model'] ?? ''), 'integer');
                    break;
                case 'file':
                    // Obligatorio solo si no quedan archivos ya subidos (al editar se conservan los que no se quitan)
                    $kept = $this->keptFiles($field['field']);
                    $rules[$key] = [RequestType::isRequired($field) && !$kept ? 'required' : 'nullable', 'array', 'max:' . (RequestType::FILE_MAX_FILES - count($kept))];
                    $rules["{$key}.*"] = ['file', 'max:' . RequestType::FILE_MAX_KB, 'extensions:' . implode(',', RequestType::FILE_EXTENSIONS), 'mimes:' . implode(',', RequestType::FILE_EXTENSIONS)];
                    break;
            }
        }

        return $rules;
    }

    /** Select estático o dinámico: una opción, o una lista si la cardinalidad es múltiple. */
    private function choiceRules(array &$rules, string $key, array $field, mixed $valueRule, ?string $cast = null): void
    {
        $presence = RequestType::isRequired($field) ? 'required' : 'nullable';

        if (RequestType::isMultiple($field)) {
            $rules[$key] = [$presence, 'array', 'max:100', ...(RequestType::isRequired($field) ? ['min:1'] : [])];
            $rules["{$key}.*"] = array_values(array_filter([$cast, 'distinct', $valueRule]));

            return;
        }

        $rules[$key] = array_values(array_filter([$presence, $cast, $valueRule]));
    }

    /** El registro debe existir en el modelo y estar disponible para el usuario (las tiendas, solo las asignadas). */
    private function modelRule(string $model): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($model) {
            if (!isset($this->getModelTypes()[$model]) || !$this->modelTypeRecords($model, [(int) $value], $this->user())) {
                $fail($model === 'stores' ? 'La tienda no existe o no está asignada a tu usuario.' : 'El registro no existe.');
            }
        };
    }

    /** Respuestas que ya tiene la solicitud (al crear, ninguna). */
    protected function currentData(): array
    {
        return [];
    }

    /** Archivos ya subidos de un campo que se conservan (los que no vienen en remove_files). */
    protected function keptFiles(string $key): array
    {
        $remove = (array) $this->input("remove_files.{$key}", []);

        return array_values(array_filter((array) ($this->currentData()[$key] ?? []), fn ($file) => !in_array($file['path'] ?? null, $remove, true)));
    }

    /** Rutas de los archivos que se quitaron al editar (se borran del disco después de guardar). */
    public function removedFiles(): array
    {
        $paths = [];

        foreach ($this->fields() as $field) {
            if ($field['type'] !== 'file') {
                continue;
            }

            $kept = array_column($this->keptFiles($field['field']), 'path');
            $current = array_column((array) ($this->currentData()[$field['field']] ?? []), 'path');
            $paths = array_merge($paths, array_diff($current, $kept));
        }

        return $paths;
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'string' => 'El campo debe ser texto.',
            'integer' => 'El campo debe ser un número entero.',
            'numeric' => 'El campo debe ser un número.',
            'boolean' => 'Debe ser sí o no.',
            'array' => 'El campo debe ser una lista.',
            'max.string' => 'El campo permite máximo :max caracteres.',
            'max.numeric' => 'El valor no puede ser mayor a :max.',
            'max.array' => 'Puedes subir máximo :max archivos más.',
            'max.file' => 'Cada archivo puede pesar máximo 10 MB.',
            'min.string' => 'El campo requiere mínimo :min caracteres.',
            'min.numeric' => 'El valor no puede ser menor a :min.',
            'min.array' => 'Elige al menos una opción.',
            'distinct' => 'La opción está repetida.',
            'mimes' => 'El contenido del archivo no corresponde a un tipo permitido.',
            'regex' => 'El formato no es válido.',
            'after' => 'La fecha debe ser posterior a :date.',
            'before' => 'La fecha debe ser anterior a :date.',
            'in' => 'La opción no es válida.',
            'date' => 'La fecha no es válida.',
            'date_format' => 'La fecha debe tener el formato AAAA-MM-DD.',
            'file' => 'Debe ser un archivo.',
            'uploaded' => 'No se pudo subir el archivo (máximo 10 MB).',
            'extensions' => 'Tipo de archivo no permitido. Permitidos: ' . implode(', ', RequestType::FILE_EXTENSIONS) . '.',
            'exists' => 'El tipo de solicitud no existe o está inactivo.',
        ];
    }

    public function attributes(): array
    {
        $attributes = [
            'request_type_id' => 'Tipo de solicitud',
            'observation' => 'Observación',
            'data' => 'Respuestas',
        ];

        foreach ($this->fields() as $field) {
            $attributes["data.{$field['field']}"] = $field['label'];
        }

        return $attributes;
    }

    /**
     * Respuestas listas para guardar: solo los campos del formulario. Los select dinámicos guardan id y nombre del registro
     * en ese momento (así la solicitud se sigue leyendo igual si después lo renombran); los archivos, nombre, ruta y url.
     */
    public function answers(): array
    {
        $answers = [];

        foreach ($this->fields() as $field) {
            $key = $field['field'];

            if ($field['type'] === 'file') {
                $answers[$key] = [...$this->keptFiles($key), ...array_map(fn ($file) => [
                    'name' => $file->getClientOriginalName(),
                    // Nombre aleatorio con la extensión ya validada (nunca la que adivine el contenido)
                    'path' => $this->uploaded[] = $path = $file->storeAs('requisitions/' . $this->user()->id, Str::random(40) . '.' . strtolower($file->getClientOriginalExtension()), 'public'),
                    'url' => Storage::disk('public')->url($path),
                    'size' => $file->getSize(),
                ], (array) $this->file("data.{$key}", []))] ?: null;
                continue;
            }

            $value = $this->input("data.{$key}");

            if ($value === null || $value === '' || $value === []) {
                $answers[$key] = $field['type'] === 'boolean' ? false : null;
                continue;
            }

            $answers[$key] = match ($field['type']) {
                'selectdinamic' => $this->records($field, $value),
                'number' => $value + 0,
                'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                'select' => RequestType::isMultiple($field) ? array_values((array) $value) : $value,
                default => $value,
            };
        }

        return $answers;
    }

    /** {id, name} del registro elegido, o la lista si es múltiple (en el orden elegido). */
    private function records(array $field, mixed $value): ?array
    {
        $ids = array_map('intval', (array) $value);
        $records = collect($this->modelTypeRecords($field['model'], $ids, $this->user()))->keyBy('id');
        $chosen = array_values(array_filter(array_map(fn ($id) => $records->get($id), $ids)));

        return RequestType::isMultiple($field) ? $chosen : ($chosen[0] ?? null);
    }

    /** Rutas de los archivos subidos en esta petición. */
    public function uploadedFiles(): array
    {
        return $this->uploaded;
    }

    /** Copia del formulario para guardar con la solicitud. */
    public function fieldsSnapshot(): array
    {
        return $this->fields();
    }
}
