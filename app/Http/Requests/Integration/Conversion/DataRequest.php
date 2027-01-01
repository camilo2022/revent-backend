<?php

namespace App\Http\Requests\Integration\Conversion;

use Illuminate\Foundation\Http\FormRequest;

class DataRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return ['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']];
    }

    public function messages(): array
    {
        return ['date.*' => 'Elige un día válido, hasta hoy.'];
    }
}
