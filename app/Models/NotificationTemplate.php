<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class NotificationTemplate extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'category',
        'severity',
        'title_template',
        'body_template',
        'email_subject_template',
        'email_body_template',
        'sms_template',
        'default_channels',
        'allowed_variables',
        'is_active',
        'is_system',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'default_channels' => 'array',
        'allowed_variables' => 'array',
        'is_active' => 'boolean',
        'is_system' => 'boolean',
    ];

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Safely substitute allowlisted {{variable}} placeholders (zero code/Blade evaluation).
     *
     * @param  array<string, scalar|null>  $variables
     * @return array{title: string, body: string, email_subject: string, email_body: string, sms_body: string}
     */
    public function render(array $variables = []): array
    {
        $allowed = is_array($this->allowed_variables) && $this->allowed_variables !== []
            ? array_map('strval', $this->allowed_variables)
            : array_keys($variables);

        $safeMap = [];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $variables)) {
                $safeMap[$key] = trim((string) ($variables[$key] ?? ''));
            }
        }

        $interpolate = static function (?string $tpl) use ($safeMap): string {
            if ($tpl === null || $tpl === '') {
                return '';
            }

            return (string) preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', static function (array $m) use ($safeMap): string {
                $k = $m[1];

                return array_key_exists($k, $safeMap) ? $safeMap[$k] : $m[0];
            }, $tpl);
        };

        $stripHeaderBreaks = static fn (string $s): string => trim((string) preg_replace('/[\r\n]+/', ' ', $s));

        $title = $stripHeaderBreaks($interpolate($this->title_template));
        $body = $interpolate($this->body_template);
        $emailSubject = $stripHeaderBreaks($interpolate($this->email_subject_template ?: $this->title_template));
        $emailBody = $interpolate($this->email_body_template ?: $this->body_template);
        $smsBody = mb_substr($stripHeaderBreaks($interpolate($this->sms_template ?: ($title.': '.$body))), 0, 480);

        return [
            'title' => $title,
            'body' => $body,
            'email_subject' => $emailSubject,
            'email_body' => $emailBody,
            'sms_body' => $smsBody,
        ];
    }
}
