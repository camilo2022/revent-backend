<?php

namespace App\Models;

use App\Observers\NotificationObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as Auditing;
use OwenIt\Auditing\Models\Audit;

/**
 * Solicitud de cualquier tipo. Lo común (tipo, fecha, estado, observación) va en columnas y quien la crea sale de la auditoría; lo que cambia
 * según el tipo va en data (respuestas) con la copia de los campos del tipo en fields.
 * Genera eventos de notificación (creación y cambio de estado) con el observer genérico de notificaciones.
 */
#[ObservedBy([NotificationObserver::class])]
class Requisition extends Model implements Auditable
{
    use Auditing, SoftDeletes;

    public const PENDING = 'Pendiente';
    public const IN_REVIEW = 'En revisión';
    public const APPROVED = 'Aprobado';
    public const IN_PROGRESS = 'En progreso';
    public const COMPLETED = 'Completado';
    public const REJECTED = 'Rechazado';

    /** A qué estados puede pasar cada estado (lo gestiona quien tiene requisitions.manage). */
    public const TRANSITIONS = [
        self::PENDING => [self::IN_REVIEW, self::REJECTED],
        self::IN_REVIEW => [self::APPROVED, self::REJECTED, self::PENDING],
        self::APPROVED => [self::IN_PROGRESS, self::REJECTED],
        self::IN_PROGRESS => [self::COMPLETED],
        self::COMPLETED => [],
        self::REJECTED => [self::PENDING],
    ];

    public static function statuses(): array
    {
        return [self::PENDING, self::IN_REVIEW, self::APPROVED, self::IN_PROGRESS, self::COMPLETED, self::REJECTED];
    }

    /** Permiso para ver y gestionar las solicitudes de todos (sin él cada quien ve solo las suyas). */
    public const VIEW_ALL = 'requisitions.view_all';

    protected $table = 'requisitions';

    protected $guard_name = 'api';

    protected $fillable = [
        'request_type_id',
        'date',
        'status',
        'observation',
        'status_observation',
        'data',
        'fields'
    ];

    protected $auditInclude = [
        'request_type_id',
        'date',
        'status',
        'observation',
        'status_observation',
        'data',
        'fields'
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'data' => 'array',
        'fields' => 'array'
    ];

    public function requestType(): BelongsTo
    {
        return $this->belongsTo(RequestType::class, 'request_type_id')->withTrashed();
    }

    /** Quien la creó: el usuario del evento «created» de la auditoría. */
    public function user_created(): HasOneThrough
    {
        return $this->hasOneThrough(User::class, Audit::class, 'auditable_id', 'id', 'id', 'user_id')
            ->where('audits.auditable_type', self::class)
            ->where('audits.event', 'created')
            ->where('audits.user_type', User::class)
            ->withTrashed()
            ->orderBy('audits.id');
    }

    /** Último que la actualizó (quien la gestiona al cambiarle el estado): el último evento «updated» de la auditoría. */
    public function user_updated(): HasOneThrough
    {
        return $this->hasOneThrough(User::class, Audit::class, 'auditable_id', 'id', 'id', 'user_id')
            ->where('audits.auditable_type', self::class)
            ->where('audits.event', 'updated')
            ->where('audits.user_type', User::class)
            ->withTrashed()
            ->orderByDesc('audits.id');
    }

    /** Solo las que creó el usuario. */
    public function scopeCreatedBy(Builder $query, int $userId): Builder
    {
        return $query->whereHas('user_created', fn (Builder $u) => $u->where('users.id', $userId));
    }

    /** Solo las del usuario, salvo que tenga el permiso de ver todas. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->can(self::VIEW_ALL) ? $query : $query->createdBy($user->id);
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
                    $sq->orWhere('observation', 'LIKE', $like)
                        // El JSON se compara en binario: se pasa a texto en minúsculas para buscar sin distinguir mayúsculas
                        ->orWhereRaw('LOWER(CAST(data AS CHAR)) LIKE ?', [mb_strtolower($like)])
                        ->orWhereHas('requestType', fn (Builder $t) => $t->where('name', 'LIKE', $like))
                        ->orWhereHas('user_created', fn (Builder $u) => $u->where('username', 'LIKE', $like));
                });
            }
        });
    }
}
