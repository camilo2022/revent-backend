<?php

namespace App\Http\Requests\Integration\SalesBudget;

use Illuminate\Foundation\Http\FormRequest;

class UploadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:xlsx', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Elige el archivo del presupuesto.',
            'file.mimes' => 'El archivo debe ser un Excel (.xlsx).',
            'file.max' => 'El archivo no puede pesar más de 10 MB.',
        ];
    }
}
