<?php

namespace App\Http\Requests\Integration\SalesBudget;

use Illuminate\Foundation\Http\FormRequest;

class TemplateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'month' => ['required', 'date_format:Y-m'],
            'warehouse' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'month.*' => 'Elige un mes válido.',
            'warehouse.*' => 'Elige una tienda de la lista.',
        ];
    }
}
