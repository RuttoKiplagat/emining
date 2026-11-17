<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class AuditLog extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'user_id',
        'action',
        'auditable_type',
        'auditable_id',
        'old_values',
        'new_values',
        'description',
        'ip_address',
        'user_agent',
        'url',
        'created_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'old_values' => 'array',
        'new_values' => 'array',
    ];

    /**
     * Redact sensitive fields from old_values.
     */
    public function getOldValuesAttribute($value): ?array
    {
        if (is_null($value)) return null;
        $data = is_array($value) ? $value : json_decode($value, true);
        return $this->redactSensitive($data);
    }

    /**
     * Redact sensitive fields from new_values.
     */
    public function getNewValuesAttribute($value): ?array
    {
        if (is_null($value)) return null;
        $data = is_array($value) ? $value : json_decode($value, true);
        return $this->redactSensitive($data);
    }

    /**
     * Recursively mask sensitive values.
     */
    protected function redactSensitive(?array $data): ?array
    {
        if (!$data) return $data;
        $sensitiveKeys = ['password', 'password_hash', 'remember_token', 'token', 'access_token', 'secret', 'password_confirmation'];
        foreach ($data as $k => $v) {
            if (in_array(strtolower((string)$k), $sensitiveKeys, true)) {
                $data[$k] = '********';
            } elseif (is_array($v)) {
                $data[$k] = $this->redactSensitive($v);
            }
        }
        return $data;
    }

    /**
     * Indicates if the model should be timestamped.
     *
     * @var bool
     */
    public $timestamps = true;

    /**
     * The name of the "updated at" column.
     *
     * @var string|null
     */
    public const UPDATED_AT = null;

    /**
     * Get the user that performed the action.
     *
     * @return BelongsTo
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get the auditable model.
     *
     * @return MorphTo
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Scope a query to only include audit logs for a specific user.
     *
     * @param Builder $query
     * @param int $userId
     * @return Builder
     */
    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope a query to only include audit logs for a specific action.
     *
     * @param Builder $query
     * @param string $action
     * @return Builder
     */
    public function scopeForAction(Builder $query, string $action): Builder
    {
        return $query->where('action', $action);
    }

    /**
     * Scope a query to only include audit logs for a specific model.
     *
     * @param Builder $query
     * @param Model|string $model
     * @param int|null $modelId
     * @return Builder
     */
    public function scopeForModel(Builder $query, Model|string $model, ?int $modelId = null): Builder
    {
        $type = $model instanceof Model ? get_class($model) : $model;
        
        $query->where('auditable_type', $type);
        
        if ($modelId !== null) {
            $query->where('auditable_id', $modelId);
        } elseif ($model instanceof Model && $model->exists) {
            $query->where('auditable_id', $model->getKey());
        }
        
        return $query;
    }

    /**
     * Scope a query to order by recent logs.
     *
     * @param Builder $query
     * @return Builder
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderBy('created_at', 'desc');
    }
}
