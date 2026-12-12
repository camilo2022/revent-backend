<?php

namespace App\Rules\StoreBudget;

use App\Models\Store;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\Auth;

/** La tienda existe, tiene bodega de Siigo y es del usuario (o el usuario opera el presupuesto de todas). */
class VisibleStore implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $store = Store::find($value);

        if (!$store) {
            $fail('La tienda no existe.');

            return;
        }

        $user = Auth::user();

        if (!$user->can('stores.budgets.view_all') && !$user->stores()->whereKey($store->id)->exists()) {
            $fail('No tienes acceso al presupuesto de esta tienda.');

            return;
        }

        if (!$store->siigo_warehouse_id) {
            $fail('La tienda no tiene bodega de Siigo asignada.');
        }
    }
}
