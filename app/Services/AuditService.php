<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Request;

class AuditService
{
    /**
     * Log a general action.
     */
    public function log(string $action, ?Model $model = null, ?array $oldValues = null, ?array $newValues = null, ?string $description = null): AuditLog
    {
        return AuditLog::create([
            'user_id' => auth()->id(),
            'action' => $action,
            'auditable_type' => $model ? get_class($model) : null,
            'auditable_id' => $model ? $model->getKey() : null,
            'old_values' => AuditLog::redactSensitivePayload($oldValues),
            'new_values' => AuditLog::redactSensitivePayload($newValues),
            'description' => $description,
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent() ? \Illuminate\Support\Str::limit((string) Request::userAgent(), 500, '') : null,
            'url' => AuditLog::sanitizeUrl(Request::fullUrl()),
        ]);
    }

    /**
     * Specialized logging for authentication events.
     */
    public function logAuth(string $action, ?User $user = null, ?string $description = null): AuditLog
    {
        return AuditLog::create([
            'user_id' => $user ? $user->id : auth()->id(),
            'action' => $action,
            'description' => $description,
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent() ? \Illuminate\Support\Str::limit((string) Request::userAgent(), 500, '') : null,
            'url' => AuditLog::sanitizeUrl(Request::fullUrl()),
        ]);
    }
}
