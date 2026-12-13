<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\AmsNotificationMail;
use App\Models\Announcement;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AmsDatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class NotificationDispatchService
{
    public function __construct(
        protected ?SmsChannelService $smsChannel = null,
        protected ?AuditService $auditService = null,
    ) {
        $this->smsChannel ??= app(SmsChannelService::class);
        $this->auditService ??= app(AuditService::class);
    }

    /**
     * Validate internal action URLs safely (blocks protocol-relative //evil.com and javascript: URIs).
     */
    public static function sanitizeActionUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $clean = trim($url);
        if ($clean === '') {
            return null;
        }
        if (! str_starts_with($clean, '/') || str_starts_with($clean, '//') || ! preg_match('#^/[a-zA-Z0-9/_?=&.-]*$#', $clean)) {
            throw ValidationException::withMessages([
                'action_url' => 'Action URL must be a safe internal portal path starting with a single slash (e.g. /academic-records).',
            ]);
        }

        return $clean;
    }

    /**
     * Read global external channel toggle settings safely.
     *
     * @return array{mail_enabled: bool, sms_enabled: bool}
     */
    public function getGlobalChannelConfig(): array
    {
        try {
            $raw = Setting::query()
                ->whereIn('key', ['mail_notifications_enabled', 'sms_notifications_enabled'])
                ->pluck('value', 'key');

            return [
                'mail_enabled' => filter_var($raw['mail_notifications_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'sms_enabled' => filter_var($raw['sms_notifications_enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            ];
        } catch (\Throwable) {
            return ['mail_enabled' => false, 'sms_enabled' => false];
        }
    }

    /**
     * Send an in-app database notification (and optionally opted-in external channels afterCommit) to a single active user.
     *
     * @param  array<string, mixed>  $meta
     * @param  array<int, string>|null  $channels
     */
    public function notifyUser(
        ?User $user,
        string $title,
        string $message,
        string $category = 'system',
        ?string $actionUrl = null,
        string $severity = 'info',
        array $meta = [],
        ?array $channels = null,
        ?string $templateCode = null,
        ?int $announcementId = null,
        ?string $emailSubject = null,
        ?string $emailBody = null,
        ?string $smsBody = null,
        bool $forceInApp = false
    ): void {
        if (! $user || ! $user->is_active) {
            return;
        }

        $categoryKey = strtolower(trim($category)) ?: 'system';
        $pref = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->where('category', $categoryKey)
            ->first();

        $isMandatory = in_array($categoryKey, NotificationPreference::MANDATORY_IN_APP_CATEGORIES, true);
        $requestedChannels = $channels ?: ['database'];
        $inAppAllowed = $forceInApp || $isMandatory || ($pref ? (bool) $pref->in_app_enabled : true);

        if (in_array('database', $requestedChannels, true) && $inAppAllowed) {
            $user->notify(new AmsDatabaseNotification(
                title: $title,
                message: $message,
                category: $categoryKey,
                actionUrl: $actionUrl,
                severity: $severity,
                meta: $meta
            ));
        }

        // External channels (mail / sms) run strictly afterCommit with isolated error catching so business transactions never roll back
        $wantsMail = in_array('mail', $requestedChannels, true) || ($pref && $pref->email_enabled);
        $wantsSms = in_array('sms', $requestedChannels, true) || ($pref && $pref->sms_enabled);

        if (! $wantsMail && ! $wantsSms) {
            return;
        }

        $userId = (int) $user->id;
        $resolvedEmailSubject = $emailSubject ?: $title;
        $resolvedEmailBody = $emailBody ?: $message;
        $resolvedSmsBody = $smsBody ?: mb_substr($title.': '.$message, 0, 480);

        $dispatchExternal = function () use (
            $userId,
            $wantsMail,
            $wantsSms,
            $categoryKey,
            $actionUrl,
            $templateCode,
            $announcementId,
            $resolvedEmailSubject,
            $resolvedEmailBody,
            $resolvedSmsBody
        ): void {
            $target = User::with(['studentProfile:id,user_id,phone', 'teacherProfile:id,user_id,phone'])->find($userId);
            if (! $target || ! $target->is_active) {
                return;
            }

            $global = $this->getGlobalChannelConfig();

            if ($wantsMail) {
                $this->deliverEmail($target, $resolvedEmailSubject, $resolvedEmailBody, $categoryKey, $actionUrl, $templateCode, $announcementId, $global['mail_enabled']);
            }

            if ($wantsSms) {
                $this->deliverSms($target, $resolvedSmsBody, $templateCode, $announcementId, $global['sms_enabled']);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatchExternal);
        } else {
            $dispatchExternal();
        }
    }

    /**
     * Render a NotificationTemplate by code and dispatch to a single user.
     *
     * @param  array<string, scalar|null>  $variables
     * @param  array<string, mixed>  $meta
     */
    public function notifyFromTemplate(
        ?User $user,
        string $templateCode,
        array $variables = [],
        ?string $actionUrl = null,
        array $meta = [],
        ?int $announcementId = null
    ): bool {
        if (! $user || ! $user->is_active) {
            return false;
        }

        $template = NotificationTemplate::query()
            ->where('code', $templateCode)
            ->where('is_active', true)
            ->first();

        if (! $template) {
            return false;
        }

        $vars = array_merge(['recipient_name' => $user->name], $variables);
        $rendered = $template->render($vars);
        $channels = is_array($template->default_channels) && $template->default_channels !== []
            ? $template->default_channels
            : ['database'];

        $this->notifyUser(
            user: $user,
            title: $rendered['title'],
            message: $rendered['body'],
            category: $template->category,
            actionUrl: $actionUrl,
            severity: $template->severity,
            meta: array_merge($meta, ['template_code' => $template->code]),
            channels: $channels,
            templateCode: $template->code,
            announcementId: $announcementId,
            emailSubject: $rendered['email_subject'],
            emailBody: $rendered['email_body'],
            smsBody: $rendered['sms_body']
        );

        return true;
    }

    /**
     * Send a database notification to all active users assigned any of the given role slugs.
     *
     * @param  array<int, string>  $roleSlugs
     */
    public function notifyRoles(
        array $roleSlugs,
        string $title,
        string $message,
        string $category = 'system',
        ?string $actionUrl = null,
        string $severity = 'info',
        array $meta = [],
        ?int $excludeUserId = null
    ): void {
        if (empty($roleSlugs)) {
            return;
        }

        $query = User::query()
            ->where('is_active', true)
            ->whereHas('roles', function ($q) use ($roleSlugs) {
                $q->whereIn('slug', $roleSlugs);
            });

        if ($excludeUserId !== null) {
            $query->where('id', '!=', $excludeUserId);
        }

        $recipients = $query->get();

        foreach ($recipients as $recipient) {
            $this->notifyUser($recipient, $title, $message, $category, $actionUrl, $severity, $meta);
        }
    }

    protected function deliverEmail(
        User $user,
        string $subject,
        string $body,
        string $category,
        ?string $actionUrl,
        ?string $templateCode,
        ?int $announcementId,
        bool $globallyEnabled
    ): NotificationDelivery {
        $email = trim((string) ($user->email ?? ''));
        $now = now();

        if (! $globallyEnabled) {
            return NotificationDelivery::create([
                'user_id' => $user->id,
                'announcement_id' => $announcementId,
                'template_code' => $templateCode,
                'channel' => 'mail',
                'recipient_address' => $email ?: null,
                'subject' => mb_substr($subject, 0, 255),
                'payload_preview' => mb_substr($body, 0, 500),
                'status' => 'skipped',
                'provider' => (string) config('mail.default', 'log'),
                'error_message' => 'External email delivery is disabled in institutional settings (mail_notifications_enabled = false).',
                'attempts' => 1,
                'last_attempted_at' => $now,
            ]);
        }

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return NotificationDelivery::create([
                'user_id' => $user->id,
                'announcement_id' => $announcementId,
                'template_code' => $templateCode,
                'channel' => 'mail',
                'recipient_address' => null,
                'subject' => mb_substr($subject, 0, 255),
                'payload_preview' => mb_substr($body, 0, 500),
                'status' => 'failed',
                'provider' => (string) config('mail.default', 'log'),
                'error_message' => 'Recipient does not have a valid email address.',
                'attempts' => 1,
                'last_attempted_at' => $now,
            ]);
        }

        try {
            Mail::to($email)->send(new AmsNotificationMail($subject, $body, $category, $actionUrl));

            return NotificationDelivery::create([
                'user_id' => $user->id,
                'announcement_id' => $announcementId,
                'template_code' => $templateCode,
                'channel' => 'mail',
                'recipient_address' => $email,
                'subject' => mb_substr($subject, 0, 255),
                'payload_preview' => mb_substr($body, 0, 500),
                'status' => 'sent',
                'provider' => (string) config('mail.default', 'log'),
                'attempts' => 1,
                'sent_at' => $now,
                'last_attempted_at' => $now,
            ]);
        } catch (\Throwable $e) {
            return NotificationDelivery::create([
                'user_id' => $user->id,
                'announcement_id' => $announcementId,
                'template_code' => $templateCode,
                'channel' => 'mail',
                'recipient_address' => $email,
                'subject' => mb_substr($subject, 0, 255),
                'payload_preview' => mb_substr($body, 0, 500),
                'status' => 'failed',
                'provider' => (string) config('mail.default', 'log'),
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'attempts' => 1,
                'last_attempted_at' => $now,
            ]);
        }
    }

    protected function deliverSms(
        User $user,
        string $body,
        ?string $templateCode,
        ?int $announcementId,
        bool $globallyEnabled
    ): NotificationDelivery {
        $phone = trim((string) ($user->phone ?: $user->studentProfile?->phone ?: $user->teacherProfile?->phone ?: ''));
        $now = now();

        if (! $globallyEnabled) {
            return NotificationDelivery::create([
                'user_id' => $user->id,
                'announcement_id' => $announcementId,
                'template_code' => $templateCode,
                'channel' => 'sms',
                'recipient_address' => $phone ?: null,
                'payload_preview' => mb_substr($body, 0, 500),
                'status' => 'skipped',
                'provider' => 'log',
                'error_message' => 'External SMS delivery is disabled in institutional settings (sms_notifications_enabled = false).',
                'attempts' => 1,
                'last_attempted_at' => $now,
            ]);
        }

        $res = $this->smsChannel->send($phone, $body);

        return NotificationDelivery::create([
            'user_id' => $user->id,
            'announcement_id' => $announcementId,
            'template_code' => $templateCode,
            'channel' => 'sms',
            'recipient_address' => $phone ?: null,
            'payload_preview' => mb_substr($body, 0, 500),
            'status' => $res['ok'] ? 'sent' : 'failed',
            'provider' => $res['provider'],
            'error_message' => $res['error'],
            'attempts' => 1,
            'sent_at' => $res['ok'] ? $now : null,
            'last_attempted_at' => $now,
        ]);
    }

    /**
     * Retry a failed or skipped external delivery record cleanly.
     */
    public function retryDelivery(NotificationDelivery $delivery, User $actor): NotificationDelivery
    {
        if (! in_array($delivery->status, ['failed', 'skipped'], true)) {
            throw ValidationException::withMessages([
                'status' => 'Only failed or skipped delivery attempts can be retried.',
            ]);
        }

        $user = $delivery->user()->with(['studentProfile:id,user_id,phone', 'teacherProfile:id,user_id,phone'])->first();
        if (! $user || ! $user->is_active) {
            throw ValidationException::withMessages(['user_id' => 'Recipient user account is inactive or no longer exists.']);
        }

        $global = $this->getGlobalChannelConfig();
        $now = now();

        if ($delivery->channel === 'mail') {
            if (! $global['mail_enabled']) {
                throw ValidationException::withMessages(['channel' => 'Enable mail_notifications_enabled in Settings before retrying email deliveries.']);
            }
            $email = trim((string) ($user->email ?? ''));
            if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw ValidationException::withMessages(['recipient_address' => 'Recipient does not have a valid email address.']);
            }
            try {
                Mail::to($email)->send(new AmsNotificationMail($delivery->subject ?: 'Institutional Notification', (string) ($delivery->payload_preview ?? '')));
                $delivery->update([
                    'recipient_address' => $email,
                    'status' => 'sent',
                    'error_message' => null,
                    'attempts' => $delivery->attempts + 1,
                    'sent_at' => $now,
                    'last_attempted_at' => $now,
                ]);
            } catch (\Throwable $e) {
                $delivery->update([
                    'status' => 'failed',
                    'error_message' => mb_substr($e->getMessage(), 0, 1000),
                    'attempts' => $delivery->attempts + 1,
                    'last_attempted_at' => $now,
                ]);
            }
        } elseif ($delivery->channel === 'sms') {
            if (! $global['sms_enabled']) {
                throw ValidationException::withMessages(['channel' => 'Enable sms_notifications_enabled in Settings before retrying SMS deliveries.']);
            }
            $phone = trim((string) ($user->phone ?: $user->studentProfile?->phone ?: $user->teacherProfile?->phone ?: ''));
            $res = $this->smsChannel->send($phone, (string) ($delivery->payload_preview ?? ''));
            $delivery->update([
                'recipient_address' => $phone ?: null,
                'status' => $res['ok'] ? 'sent' : 'failed',
                'provider' => $res['provider'],
                'error_message' => $res['error'],
                'attempts' => $delivery->attempts + 1,
                'sent_at' => $res['ok'] ? $now : null,
                'last_attempted_at' => $now,
            ]);
        }

        $this->auditService->log(
            'notification_delivery_retried',
            $delivery,
            null,
            ['status' => $delivery->status, 'attempts' => $delivery->attempts],
            sprintf('Retried %s notification delivery #%d (outcome: %s)', $delivery->channel, $delivery->id, $delivery->status)
        );

        return $delivery->fresh(['user:id,name,username,email']);
    }

    /**
     * Get full normalized preference matrix for a user across all 8 categories.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getPreferencesForUser(User $user): array
    {
        $saved = NotificationPreference::query()
            ->where('user_id', $user->id)
            ->get()
            ->keyBy('category');

        $out = [];
        foreach (NotificationPreference::CATEGORIES as $cat => $label) {
            $row = $saved->get($cat);
            $mandatory = in_array($cat, NotificationPreference::MANDATORY_IN_APP_CATEGORIES, true);
            $out[] = [
                'category' => $cat,
                'label' => $label,
                'in_app_enabled' => $mandatory ? true : ($row ? (bool) $row->in_app_enabled : true),
                'in_app_locked' => $mandatory,
                'email_enabled' => $row ? (bool) $row->email_enabled : false,
                'sms_enabled' => $row ? (bool) $row->sms_enabled : false,
            ];
        }

        return $out;
    }

    /**
     * Save self-scoped notification channel preferences for a user.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    public function updatePreferencesForUser(User $user, array $items): array
    {
        $validCategories = array_keys(NotificationPreference::CATEGORIES);

        DB::transaction(function () use ($user, $items, $validCategories) {
            foreach ($items as $item) {
                $cat = strtolower(trim((string) ($item['category'] ?? '')));
                if (! in_array($cat, $validCategories, true)) {
                    continue;
                }
                $mandatory = in_array($cat, NotificationPreference::MANDATORY_IN_APP_CATEGORIES, true);
                NotificationPreference::updateOrCreate(
                    ['user_id' => $user->id, 'category' => $cat],
                    [
                        'in_app_enabled' => $mandatory ? true : (bool) ($item['in_app_enabled'] ?? true),
                        'email_enabled' => (bool) ($item['email_enabled'] ?? false),
                        'sms_enabled' => (bool) ($item['sms_enabled'] ?? false),
                    ]
                );
            }
        });

        return $this->getPreferencesForUser($user);
    }

    /**
     * Resolve active target user recipients for an Announcement audience specification.
     *
     * @param  array<int, int|string>|null  $targetIds
     * @return Collection<int, User>
     */
    public function resolveAnnouncementRecipients(string $scope, ?array $targetIds = null): Collection
    {
        $ids = is_array($targetIds) ? array_values(array_filter($targetIds, fn ($v) => $v !== null && $v !== '')) : [];

        return match ($scope) {
            'all' => User::query()->where('is_active', true)->get(),
            'roles' => $ids === []
                ? collect()
                : User::query()
                    ->where('is_active', true)
                    ->whereHas('roles', fn ($q) => $q->whereIn('slug', array_map('strval', $ids)))
                    ->get(),
            'department' => $ids === []
                ? collect()
                : User::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($ids) {
                        $intIds = array_map('intval', $ids);
                        $q->whereHas('studentProfile.program', fn ($pq) => $pq->whereIn('department_id', $intIds))
                            ->orWhereHas('teacherProfile.departments', fn ($dq) => $dq->whereIn('departments.id', $intIds));
                    })
                    ->get(),
            'program' => $ids === []
                ? collect()
                : User::query()
                    ->where('is_active', true)
                    ->whereHas('studentProfile', fn ($sq) => $sq->whereIn('program_id', array_map('intval', $ids)))
                    ->get(),
            'class_group' => $ids === []
                ? collect()
                : User::query()
                    ->where('is_active', true)
                    ->where(function ($q) use ($ids) {
                        $intIds = array_map('intval', $ids);
                        $q->whereHas('studentProfile.classes', fn ($cq) => $cq->whereIn('class_student.class_group_id', $intIds)->where('class_student.status', 'active'))
                            ->orWhereHas('teacherProfile.assignments', fn ($aq) => $aq->whereIn('class_group_id', $intIds)->where('status', 'active'));
                    })
                    ->get(),
            default => collect(),
        };
    }

    /**
     * Publish an announcement cleanly and dispatch to every targeted active recipient.
     */
    public function publishAnnouncement(Announcement $announcement, User $actor): Announcement
    {
        if ($announcement->status === 'published') {
            throw ValidationException::withMessages(['status' => 'This announcement has already been published.']);
        }

        $recipients = $this->resolveAnnouncementRecipients($announcement->target_scope, $announcement->target_ids);
        if ($recipients->isEmpty()) {
            throw ValidationException::withMessages(['target_scope' => 'No active users match the selected target audience.']);
        }

        $channels = is_array($announcement->channels) && $announcement->channels !== []
            ? $announcement->channels
            : ['database'];

        $updated = DB::transaction(function () use ($announcement, $actor, $recipients) {
            $locked = Announcement::whereKey($announcement->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'published') {
                throw ValidationException::withMessages(['status' => 'This announcement has already been published.']);
            }

            $locked->update([
                'status' => 'published',
                'published_at' => now(),
                'published_by' => $actor->id,
                'recipients_count' => $recipients->count(),
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'announcement_published',
                $locked,
                ['status' => 'draft'],
                ['status' => 'published', 'recipients_count' => $recipients->count(), 'target_scope' => $locked->target_scope],
                sprintf('Published announcement "%s" to %d recipient(s)', $locked->title, $recipients->count())
            );

            return $locked->fresh();
        });

        foreach ($recipients as $recipient) {
            $this->notifyUser(
                user: $recipient,
                title: $updated->title,
                message: $updated->body,
                category: $updated->category ?: 'system',
                actionUrl: $updated->action_url,
                severity: $updated->severity ?: 'info',
                meta: ['announcement_id' => $updated->id, 'target_scope' => $updated->target_scope],
                channels: $channels,
                templateCode: 'general_announcement',
                announcementId: $updated->id
            );
        }

        return $updated->fresh(['creator:id,name,username', 'publisher:id,name,username']);
    }

    /**
     * Retrieve active non-expired published announcements relevant to the authenticated user.
     *
     * @return Collection<int, Announcement>
     */
    public function activeAnnouncementsForUser(User $user): Collection
    {
        $roleSlugs = $user->roles->pluck('slug')->all();
        $studentProfile = $user->studentProfile;
        $teacherProfile = $user->teacherProfile;

        $deptIds = [];
        if ($studentProfile?->program?->department_id) {
            $deptIds[] = (int) $studentProfile->program->department_id;
        }
        if ($teacherProfile) {
            $teacherDeptIds = DB::table('department_teacher')
                ->where('teacher_id', $teacherProfile->id)
                ->pluck('department_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $deptIds = array_values(array_unique(array_merge($deptIds, $teacherDeptIds)));
        }
        $progIds = $studentProfile?->program_id ? [(int) $studentProfile->program_id] : [];
        $classIds = [];
        if ($studentProfile) {
            $classIds = DB::table('class_student')
                ->where('student_profile_id', $studentProfile->id)
                ->where('status', 'active')
                ->pluck('class_group_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }
        if ($teacherProfile) {
            $tClassIds = DB::table('teacher_assignments')
                ->where('teacher_profile_id', $teacherProfile->id)
                ->where('status', 'active')
                ->whereNull('deleted_at')
                ->pluck('class_group_id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $classIds = array_values(array_unique(array_merge($classIds, $tClassIds)));
        }

        return Announcement::query()
            ->with('publisher:id,name')
            ->where('status', 'published')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('is_pinned')
            ->orderByDesc('published_at')
            ->limit(25)
            ->get()
            ->filter(function (Announcement $ann) use ($roleSlugs, $deptIds, $progIds, $classIds) {
                $targets = is_array($ann->target_ids) ? $ann->target_ids : [];

                return match ($ann->target_scope) {
                    'all' => true,
                    'roles' => count(array_intersect($roleSlugs, array_map('strval', $targets))) > 0,
                    'department' => count(array_intersect($deptIds, array_map('intval', $targets))) > 0,
                    'program' => count(array_intersect($progIds, array_map('intval', $targets))) > 0,
                    'class_group' => count(array_intersect($classIds, array_map('intval', $targets))) > 0,
                    default => false,
                };
            })
            ->values();
    }
}
