<?php

namespace App\Http\Requests\Requisition;

use App\Models\Requisition;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Validator;

/** Cambiar el estado de una solicitud (gestión de otra persona): solo a los estados permitidos desde el actual; rechazar exige el motivo. */
class RequisitionStatusRequest extends FormRequest
{
    private ?Requisition $requisition = null;

    protected function failedValidation(ValidatorContract $validator)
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
            'id' => ['required', 'exists:requisitions,id,deleted_at,NULL'],
            'status' => ['required', 'string', 'in:' . implode(',', array_keys(Requisition::STATUSES))],
            'status_observation' => ['nullable', 'string', 'max:1000', 'required_if:status,rejected'],
        ];
    }

    public function requisition(): ?Requisition
    {
        // Solo las que el usuario puede ver: una ajena no revela su estado
        return $this->requisition ??= Requisition::visibleTo($this->user())->find($this->route('id'));
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            $requisition = $this->requisition();

            if (!$requisition || $validator->errors()->hasAny(['id', 'status'])) {
                return;
            }

            // Quien crea una solicitud no la gestiona: la gestiona otra persona
            if ((int) $requisition->user_id === (int) $this->user()->id) {
                $validator->errors()->add('status', 'No puedes gestionar una solicitud que creaste tú.');

                return;
            }

            $allowed = Requisition::TRANSITIONS[$requisition->status] ?? [];

            if (!in_array($this->input('status'), $allowed, true)) {
                $from = Requisition::STATUSES[$requisition->status];
                $to = array_map(fn ($status) => Requisition::STATUSES[$status], $allowed);
                $validator->errors()->add('status', "Desde «{$from}» solo se puede pasar a: " . ($to ? implode(', ', $to) : 'ningún estado') . '.');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'required' => 'El campo es requerido.',
            'required_if' => 'Escribe el motivo del rechazo.',
            'string' => 'El campo debe ser texto.',
            'max' => 'El campo permite máximo :max caracteres.',
            'in' => 'El valor no es válido. Permitidos: :values.',
            'exists' => 'No hay ningún registro.',
        ];
    }

    public function attributes(): array
    {
        return [
            'id' => 'Identificador de la solicitud',
            'status' => 'Estado',
            'status_observation' => 'Observación de gestión',
        ];
    }

    protected function prepareForValidation()
    {
        $this->merge(['id' => $this->route('id')]);
    }
}
