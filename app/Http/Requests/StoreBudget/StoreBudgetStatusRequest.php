<?php

namespace App\Http\Requests\StoreBudget;

use App\Rules\StoreBudget\VisibleStore;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class StoreBudgetStatusRequest extends FormRequest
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
        ];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'period.date_format' => 'El mes debe ir como AAAA-MM, por ejemplo 2027-01.',
        ];
    }

    public function attributes(): array
    {
        return [
            'store_id' => 'Tienda',
            'period' => 'Mes del presupuesto',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['store_id' => $this->route('store_id')]);
    }
}
