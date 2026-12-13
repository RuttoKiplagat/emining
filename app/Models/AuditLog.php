<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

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

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('Audit logs are immutable and cannot be modified.');
        });

        static::deleting(function (): void {
            throw new \LogicException('Audit logs are immutable and cannot be deleted.');
        });
    }

    /**
     * Redact sensitive fields before writing old_values to persistent storage.
     */
    public function setOldValuesAttribute($value): void
    {
        if (is_null($value)) {
            $this->attributes['old_values'] = null;

            return;
        }

        $data = is_array($value) ? $value : json_decode((string) $value, true);
        $redacted = is_array($data) ? self::redactSensitivePayload($data) : null;
        $this->attributes['old_values'] = $redacted === null ? null : json_encode($redacted);
    }

    /**
     * Redact sensitive fields before writing new_values to persistent storage.
     */
    public function setNewValuesAttribute($value): void
    {
        if (is_null($value)) {
            $this->attributes['new_values'] = null;

            return;
        }

        $data = is_array($value) ? $value : json_decode((string) $value, true);
        $redacted = is_array($data) ? self::redactSensitivePayload($data) : null;
        $this->attributes['new_values'] = $redacted === null ? null : json_encode($redacted);
    }

    /**
     * Redact sensitive fields from old_values.
     */
    public function getOldValuesAttribute($value): ?array
    {
        if (is_null($value)) {
            return null;
        }
        $data = is_array($value) ? $value : json_decode($value, true);

        return self::redactSensitivePayload($data);
    }

    /**
     * Redact sensitive fields from new_values.
     */
    public function getNewValuesAttribute($value): ?array
    {
        if (is_null($value)) {
            return null;
        }
        $data = is_array($value) ? $value : json_decode($value, true);

        return self::redactSensitivePayload($data);
    }

    /**
     * Recursively mask sensitive values (safe for both write-time and read-time redaction).
     */
    public static function redactSensitivePayload(?array $data): ?array
    {
        if (! $data) {
            return $data;
        }
        $safePolicyKeys = [
            'password_min_length',
            'password_expiry_days',
            'password_history_count',
            'must_change_password',
            'password_changed_at',
        ];
        $sensitiveKeys = [
            'password',
            'password_hash',
            'remember_token',
            'token',
            'access_token',
            'secret',
            'password_confirmation',
            'passkey',
            'consumer_key',
            'consumer_secret',
            'webhook_secret',
            'authorization',
            'api_key',
            'client_secret',
        ];
        foreach ($data as $k => $v) {
            $lowerKey = strtolower((string) $k);
            if (in_array($lowerKey, $safePolicyKeys, true)) {
                continue;
            }

            $isSensitive = in_array($lowerKey, $sensitiveKeys, true)
                || str_contains($lowerKey, 'password')
                || str_contains($lowerKey, 'secret')
                || str_contains($lowerKey, 'token')
                || str_contains($lowerKey, 'api_key')
                || str_contains($lowerKey, 'passkey')
                || str_contains($lowerKey, 'private_key');

            if ($isSensitive) {
                $data[$k] = '********';
            } elseif (is_array($v)) {
                $data[$k] = self::redactSensitivePayload($v);
            }
        }

        return $data;
    }

    /**
     * Recursively mask sensitive values.
     */
    protected function redactSensitive(?array $data): ?array
    {
        return self::redactSensitivePayload($data);
    }

    /**
     * Strip or mask secret query parameters from audited URLs (e.g. M-Pesa webhook ?token=...).
     */
    public static function sanitizeUrl(?string $url): ?string
    {
        if ($url === null || trim($url) === '') {
            return null;
        }

        $sanitized = preg_replace(
            '/([?&](?:token|secret|webhook_secret|password|passkey|consumer_key|consumer_secret|access_token|authorization|api_key|client_secret)=)([^&#]*)/i',
            '$1[REDACTED]',
            $url
        ) ?? $url;

        return Str::limit($sanitized, 500, '');
    }

    /**
     * Always redact sensitive tokens from persisted or returned audit log URLs.
     */
    public function getUrlAttribute($value): ?string
    {
        return self::sanitizeUrl($value !== null ? (string) $value : null);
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
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * Get the auditable model.
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Scope a query to only include audit logs for a specific user.
     */
    public function scopeForUser(Builder $query, int $userId): Builder
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope a query to only include audit logs for a specific action.
     */
    public function scopeForAction(Builder $query, string $action): Builder
    {
        return $query->where('action', $action);
    }

    /**
     * Scope a query to only include audit logs for a specific model.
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
     */
    public function scopeRecent(Builder $query): Builder
    {
        return $query->orderBy('created_at', 'desc');
    }
}
