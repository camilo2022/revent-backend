<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as Auditing;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Evento de notificación (como en Kanri): subítem del ítem «Eventos de notificación». Es la entidad que genera alertas
 * (por ahora la solicitud). Su settings declara:
 *   key        llave de código (requisition)
 *   label      nombre visible
 *   variables  pestañas → grupos → campos que comparten todas sus alertas
 *   triggers   disparadores: modelo y método del observer (observer), campos vigilados (watch), campos que sirven de
 *              condición (fields, con sus opciones), parámetros numéricos (parameters) y variables propias
 */
class NotificationEvent extends Model implements Auditable
{
    use Auditing, SoftDeletes;

    public const ITEM_ID = 21;

    public const REQUISITION = 'requisition';

    protected $table = 'subitems';

    protected $guard_name = 'api';

    protected $fillable = [
        'item_id',
        'name',
        'description',
        'settings'
    ];

    protected $auditInclude = [
        'item_id',
        'name',
        'description',
        'settings'
    ];

    protected $casts = [
        'settings' => 'array'
    ];

    protected static function booted()
    {
        static::addGlobalScope('item_id', function (Builder $builder) {
            $builder->where('item_id', self::ITEM_ID);
        });

        static::creating(function ($model) {
            $model->item_id = self::ITEM_ID;
        });

        static::updating(function ($model) {
            $model->item_id = self::ITEM_ID;
        });
    }

    public function scopeKey(Builder $query, string $key): Builder
    {
        return $query->where('settings->key', $key);
    }

    /** Disparador del evento por su llave. */
    public function trigger(?string $key): ?array
    {
        return collect($this->settings['triggers'] ?? [])->firstWhere('key', $key);
    }
}
