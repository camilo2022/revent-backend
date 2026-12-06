<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as Auditing;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * Tipo de notificación o alerta (como en Kanri): subítem del ítem «Alertas de notificación». Se crea sobre un evento y un
 * disparador. Su settings guarda:
 *   event, trigger    evento (NotificationEvent) y disparador que la activan
 *   conditions        [{field, operator (= o !=), value}]: todas deben cumplirse; vacía = siempre
 *   parameters        valores de los parámetros numéricos del disparador (por ejemplo días), si los declara
 *   icon, color       ícono de CoreUI (cilBell) y color #RRGGBB
 *   title, message    título y mensaje (HTML del editor con las variables como span[data-variable])
 *   recipients        [{model_type}]: modelos de destinatario; los registros elegidos van en model_has_subitems
 *   notify_creator    también le llega a quien creó el registro (por ejemplo el dueño de la solicitud)
 *   exclude_actor     no le llega a quien hizo la acción
 *   active            si está activa
 */
class NotificationType extends Model implements Auditable
{
    use Auditing, SoftDeletes;

    public const ITEM_ID = 20;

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

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    /** Registros de un modelo elegidos como destinatarios (permisos, cargos o usuarios), en model_has_subitems. */
    public function related(string $model): MorphToMany
    {
        return $this->morphedByMany($model, 'model', 'model_has_subitems', 'subitem_id', 'model_id');
    }

    /** Evento al que pertenece la alerta. */
    public function notificationEvent(): ?NotificationEvent
    {
        return NotificationEvent::key((string) ($this->settings['event'] ?? ''))->first();
    }

    /** Disparador de la alerta dentro de su evento. */
    public function notificationTrigger(): ?array
    {
        return $this->notificationEvent()?->trigger($this->settings['trigger'] ?? null);
    }

    /**
     * Variables del mensaje: las de su evento más las de su disparador.
     */
    public function resolvedVariables(): array
    {
        return array_merge($this->notificationEvent()?->settings['variables'] ?? [], $this->notificationTrigger()['variables'] ?? []);
    }

    public function scopeEvent(Builder $query, string $key): Builder
    {
        return $query->where('settings->event', $key);
    }

    public function scopeTrigger(Builder $query, string $key): Builder
    {
        return $query->where('settings->trigger', $key);
    }

    public function scopeSearch(Builder $query, ?string $search = null): Builder
    {
        $search = trim((string) $search);
        if ($search === '') return $query;

        $terms = preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY);

        return $query->where(function (Builder $q) use ($terms) {
            foreach ($terms as $term) {
                $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $term) . '%';

                $q->where(function (Builder $sq) use ($like) {
                    $sq->orWhere('name', 'LIKE', $like)
                        ->orWhere('description', 'LIKE', $like)
                        ->orWhere('settings->title', 'LIKE', $like);
                });
            }
        });
    }
}
