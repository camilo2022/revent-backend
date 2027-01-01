<?php

namespace App\Http\Requests\Integration\SalesInventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            // Vacío = todas las tiendas juntas
            'store' => ['nullable', 'integer'],
            'days' => ['required', 'integer', Rule::in(config('siigo.sales_inventory.periods'))],
        ];
    }

    public function messages(): array
    {
        return [
            'store.*' => 'Elige una tienda válida.',
            'days.*' => 'Elige un periodo de ventas válido.',
        ];
    }
}
