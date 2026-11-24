<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as Auditing;

/**
 * Solicitud de cualquier tipo. Lo común (tipo, quien la crea, fecha, estado, observación) va en columnas; lo que cambia
 * según el tipo va en data (respuestas) con la copia de los campos del tipo en fields.
 */
class Requisition extends Model implements Auditable
{
    use Auditing, SoftDeletes;

    /** Estados y su nombre. */
    public const STATUSES = [
        'pending' => 'Pendiente',
        'in_review' => 'En revisión',
        'approved' => 'Aprobada',
        'in_process' => 'En proceso',
        'completed' => 'Completada',
        'rejected' => 'Rechazada',
    ];

    /** A qué estados puede pasar cada estado (lo gestiona quien tiene requisitions.manage). */
    public const TRANSITIONS = [
        'pending' => ['in_review', 'rejected'],
        'in_review' => ['approved', 'rejected', 'pending'],
        'approved' => ['in_process', 'rejected'],
        'in_process' => ['completed'],
        'completed' => [],
        'rejected' => ['pending'],
    ];

    /** Permiso para ver y gestionar las solicitudes de todos (sin él cada quien ve solo las suyas). */
    public const VIEW_ALL = 'requisitions.view_all';

    protected $table = 'requisitions';

    protected $guard_name = 'api';

    protected $fillable = [
        'request_type_id',
        'user_id',
        'date',
        'status',
        'observation',
        'status_observation',
        'data',
        'fields'
    ];

    protected $auditInclude = [
        'request_type_id',
        'user_id',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Solo las del usuario, salvo que tenga el permiso de ver todas. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->can(self::VIEW_ALL) ? $query : $query->where('user_id', $user->id);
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
                        ->orWhereHas('user', fn (Builder $u) => $u->where('username', 'LIKE', $like));
                });
            }
        });
    }
}
