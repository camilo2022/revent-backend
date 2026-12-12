<?php

namespace App\Http\Requests\Integration\SalesBudget;

/** Pedir la plantilla por correo: solo a correos de la empresa o autorizados para cargar el presupuesto. */
class SyncRequest extends TemplateRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'email' => ['required', 'email', 'max:254', function ($attribute, $value, $fail) {
                $email = strtolower(trim($value));

                if (!str_ends_with($email, '@' . config('siigo.mail.domain')) && !in_array($email, config('siigo.access.sales_budget'), true)) {
                    $fail('El correo debe ser @' . config('siigo.mail.domain') . '.');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return parent::messages() + [
            'email.required' => 'Escribe el correo al que enviamos la plantilla.',
            'email.email' => 'Escribe un correo válido.',
        ];
    }
}
