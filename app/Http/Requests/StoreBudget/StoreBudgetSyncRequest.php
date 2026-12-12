<?php

namespace App\Http\Requests\StoreBudget;

use App\Models\Store;
use App\Rules\StoreBudget\VisibleStore;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** Pedir la plantilla por correo cuando las ventas del año anterior no están sincronizadas. */
class StoreBudgetSyncRequest extends FormRequest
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
            'store_id' => ['required', new VisibleStore()],
            'period' => ['required', 'date_format:Y-m'],
            'email' => ['required', 'email', 'max:255', 'regex:/^[a-zA-Z0-9._%+-]+@' . preg_quote((string) config('siigo.mail.domain'), '/') . '$/'],
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'period.date_format' => 'El mes debe ir como AAAA-MM, por ejemplo 2027-01.',
            'email.email' => 'Debe ser un correo electrónico válido.',
            'email.regex' => 'El correo debe pertenecer al dominio @' . config('siigo.mail.domain') . '.',
        ];
    }

    public function attributes(): array
    {
        return [
            'store_id' => 'Tienda',
            'period' => 'Mes del presupuesto',
            'email' => 'Correo',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['store_id' => $this->route('store_id'), 'email' => strtolower(trim((string) $this->input('email')))]);
    }

    /** Bodega de Siigo de la tienda. */
    public function warehouse(): int
    {
        return (int) Store::findOrFail($this->route('store_id'))->siigo_warehouse_id;
    }
}
