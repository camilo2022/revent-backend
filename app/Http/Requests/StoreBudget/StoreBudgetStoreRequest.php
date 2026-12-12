<?php

namespace App\Http\Requests\StoreBudget;

use App\Models\Store;
use App\Rules\StoreBudget\VisibleStore;
use App\Services\SalesBudget\SalesBudgetImportService;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Carga de la plantilla llena: se revisa completa y debe ser de esta tienda. */
class StoreBudgetStoreRequest extends FormRequest
{
    private ?array $budget = null;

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
            'store_id' => ['required', new VisibleStore()],
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
            'replace' => ['required', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $store = Store::findOrFail($this->route('store_id'));
            $warehouse = (int) $store->siigo_warehouse_id;
            $result = app(SalesBudgetImportService::class)->read($this->file('file')->getRealPath());
            $errors = $result['errors'];

            // La plantilla de otra tienda (o la de todas) no se carga aquí
            if (!$errors && array_keys($result['stores']) !== [$warehouse]) {
                $errors[] = "El archivo no es de {$store->name}. Descarga la plantilla desde esta tienda.";
            }

            foreach ($errors as $message) {
                $validator->errors()->add('file', $message);
            }

            if (!$errors) {
                $data = $result['stores'][$warehouse];

                $this->budget = [
                    'period' => $result['month'],
                    'value' => $data['total'],
                    'settings' => ['days' => array_map(fn ($day) => round($day['amount'] * 100 / $data['total'], 8), $data['days'])],
                ];
            }
        }];
    }

    /** @return array{period:string,value:int,settings:array} presupuesto leído del Excel */
    public function budget(): array
    {
        return $this->budget;
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'file.mimes' => 'El archivo debe ser un Excel (.xlsx).',
            'file.max' => 'El archivo no puede pesar más de 10 MB.',
            'boolean' => 'Debe ser verdadero o falso.',
        ];
    }

    public function attributes(): array
    {
        return [
            'store_id' => 'Tienda',
            'file' => 'Archivo',
            'replace' => 'Reemplazar el presupuesto del mes',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['store_id' => $this->route('store_id'), 'replace' => $this->boolean('replace')]);
    }
}
