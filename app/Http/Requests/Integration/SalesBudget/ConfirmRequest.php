<?php

namespace App\Http\Requests\Integration\SalesBudget;

use Illuminate\Foundation\Http\FormRequest;

class ConfirmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'key' => ['required', 'uuid'],
        ];
    }

    public function messages(): array
    {
        return [
            'key.*' => 'Sube el archivo otra vez.',
        ];
    }
}
