<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as Auditing;

/** Presupuesto de ventas de una tienda en un mes: el total en pesos y, en settings.days, el porcentaje de cada día. */
class StoreBudget extends Model implements Auditable
{
    use Auditing;

    protected $table = 'store_budgets';

    protected $guard_name = 'api';

    protected $fillable = [
        'store_id',
        'period',
        'value',
        'settings'
    ];

    protected $auditInclude = [
        'store_id',
        'period',
        'value',
        'settings'
    ];

    protected $casts = [
        'store_id' => 'integer',
        'value' => 'integer',
        'settings' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class)->withTrashed();
    }

    /** Con stores.budgets.view_all se ven los de todas las tiendas; sin él, solo los de las tiendas asignadas. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->can('stores.budgets.view_all')
            ? $query
            : $query->whereIn('store_id', $user->stores()->pluck('stores.id'));
    }

    /**
     * Pesos de cada día según su porcentaje. Los que sobran o faltan por redondeo van al día más grande,
     * así los días siempre suman exacto el total.
     *
     * @return array<string,int> Y-m-d => pesos
     */
    public function amounts(): array
    {
        $days = $this->settings['days'] ?? [];

        if (!$days) {
            return [];
        }

        ksort($days);
        $amounts = array_map(fn ($percent) => (int) round($this->value * $percent / 100), $days);
        $amounts[array_search(max($amounts), $amounts, true)] += $this->value - array_sum($amounts);

        return $amounts;
    }
}
