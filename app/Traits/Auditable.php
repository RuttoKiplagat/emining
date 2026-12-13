<?php

declare(strict_types=1);

namespace App\Traits;

use App\Models\AuditLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Request;

trait Auditable
{
    /**
     * Boot the Auditable trait for a model.
     *
     * @return void
     */
    public static function bootAuditable(): void
    {
        static::created(function (Model $model) {
            $model->audit('created');
        });

        static::updated(function (Model $model) {
            $model->audit('updated');
        });

        static::deleted(function (Model $model) {
            $model->audit('deleted');
        });
    }

    /**
     * Audit the model event.
     *
     * @param string $action
     * @return void
     */
    protected function audit(string $action): void
    {
        $oldValues = [];
        $newValues = [];

        $excluded = property_exists($this, 'auditExclude') ? $this->auditExclude : [];

        if ($action === 'created') {
            $newValues = $this->getAttributes();
        } elseif ($action === 'updated') {
            $oldValues = array_intersect_key($this->getOriginal(), $this->getDirty());
            $newValues = $this->getDirty();
        } elseif ($action === 'deleted') {
            $oldValues = $this->getAttributes();
        }

        // Remove excluded fields
        foreach ($excluded as $field) {
            unset($oldValues[$field], $newValues[$field]);
        }

        if (empty($oldValues) && empty($newValues) && $action === 'updated') {
            return;
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $action,
            'auditable_type' => static::class,
            'auditable_id' => $this->getKey(),
            'old_values' => empty($oldValues) ? null : AuditLog::redactSensitivePayload($oldValues),
            'new_values' => empty($newValues) ? null : AuditLog::redactSensitivePayload($newValues),
            'description' => sprintf('%s was %s', class_basename(static::class), $action),
            'ip_address' => Request::ip(),
            'user_agent' => Request::userAgent() ? \Illuminate\Support\Str::limit((string) Request::userAgent(), 500, '') : null,
            'url' => AuditLog::sanitizeUrl(Request::fullUrl()),
        ]);
    }
}
