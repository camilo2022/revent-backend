<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Contracts\Auditable;
use OwenIt\Auditing\Auditable as Auditing;

/**
 * Tipo de solicitud: subítem del ítem «Tipos de solicitud». Su formulario va en settings.form, con la misma forma que
 * los formularios configurables de Kanri: [{field, label, type, rules[], options, model, cardinality, section, help}].
 *  - field: nombre del campo en inglés (snake_case), es la clave con que se guarda la respuesta.
 *  - rules: reglas de Laravel (required, min:, max:, regex:, after:, before:); el in: de un select se arma con sus opciones.
 *  - select: opciones escritas a mano; selectdinamic: un modelo de App\Traits\ModelTypes. Ambos con cardinality single|multiple.
 */
class RequestType extends Model implements Auditable
{
    use Auditing, SoftDeletes;

    public const ITEM_ID = 19;

    /** Tipos de campo del formulario. */
    public const FIELD_TYPES = [
        'text' => 'Texto corto',
        'textarea' => 'Área de texto',
        'number' => 'Número',
        'date' => 'Fecha',
        'datetime' => 'Fecha y hora',
        'boolean' => 'Sí / No',
        'select' => 'Select estático (opciones definidas)',
        'selectdinamic' => 'Select dinámico (de un modelo)',
        'file' => 'Archivos (subir)',
    ];

    /** Reglas que se pueden configurar en cada tipo de campo (además de required). */
    public const RULES_BY_TYPE = [
        'text' => ['min', 'max', 'regex'],
        'textarea' => ['min', 'max', 'regex'],
        'number' => ['min', 'max'],
        'date' => ['after', 'before'],
        'datetime' => ['after', 'before'],
        'boolean' => [],
        'select' => [],
        'selectdinamic' => [],
        'file' => [],
    ];

    /** Tipos que eligen una o varias opciones. */
    public const WITH_CARDINALITY = ['select', 'selectdinamic'];

    /** Campos de tipo archivo: máximo de archivos por campo, peso máximo (KB) y extensiones permitidas. */
    public const FILE_MAX_FILES = 10;
    public const FILE_MAX_KB = 10240;
    public const FILE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'zip'];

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

    public function requisitions(): HasMany
    {
        return $this->hasMany(Requisition::class, 'request_type_id');
    }

    /** Campos del formulario del tipo. */
    public function fields(): array
    {
        return $this->settings['form'] ?? [];
    }

    /** ¿El campo es obligatorio? (lleva la regla required) */
    public static function isRequired(array $field): bool
    {
        return in_array('required', $field['rules'] ?? [], true);
    }

    /** ¿El campo elige varias opciones? */
    public static function isMultiple(array $field): bool
    {
        return ($field['cardinality'] ?? 'single') === 'multiple';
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
                        ->orWhere('description', 'LIKE', $like);
                });
            }
        });
    }
}
