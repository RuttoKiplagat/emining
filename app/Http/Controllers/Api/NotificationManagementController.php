<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\ClassGroup;
use App\Models\Department;
use App\Models\NotificationDelivery;
use App\Models\NotificationPreference;
use App\Models\NotificationTemplate;
use App\Models\Program;
use App\Models\Role;
use App\Services\AuditService;
use App\Services\NotificationDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class NotificationManagementController extends Controller
{
    public function __construct(
        protected NotificationDispatchService $dispatchService,
        protected AuditService $auditService,
    ) {}

    public function lookups(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Announcement::class);

        return response()->json([
            'success' => true,
            'data' => [
                'roles' => Role::query()->orderBy('name')->get(['id', 'name', 'slug']),
                'departments' => Department::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
                'programs' => Program::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
                'classes' => ClassGroup::query()->where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
                'categories' => NotificationPreference::CATEGORIES,
                'channels' => $this->dispatchService->getGlobalChannelConfig(),
            ],
        ]);
    }

    // ─── Notification Templates ──────────────────────────────────────────────

    public function templatesIndex(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', NotificationTemplate::class);

        $query = NotificationTemplate::query()->orderBy('category')->orderBy('name');

        if ($request->filled('category') && $request->input('category') !== 'all') {
            $query->where('category', (string) $request->input('category'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('code', 'like', "%{$term}%")
                    ->orWhere('name', 'like', "%{$term}%")
                    ->orWhere('title_template', 'like', "%{$term}%");
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        Gate::authorize('manage', NotificationTemplate::class);

        $validated = $request->validate([
            'code' => ['required', 'string', 'max:80', 'regex:/^[a-z0-9_]+$/', 'unique:notification_templates,code'],
            'name' => ['required', 'string', 'max:150'],
            'category' => ['required', 'string', Rule::in(array_keys(NotificationPreference::CATEGORIES))],
            'severity' => ['required', 'string', 'in:info,success,warning,danger'],
            'title_template' => ['required', 'string', 'max:255'],
            'body_template' => ['required', 'string', 'max:3000'],
            'email_subject_template' => ['nullable', 'string', 'max:255'],
            'email_body_template' => ['nullable', 'string', 'max:5000'],
            'sms_template' => ['nullable', 'string', 'max:480'],
            'default_channels' => ['nullable', 'array'],
            'default_channels.*' => ['string', 'in:database,mail,sms'],
            'allowed_variables' => ['nullable', 'array'],
            'allowed_variables.*' => ['string', 'max:60', 'regex:/^[a-zA-Z0-9_]+$/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['default_channels'] = ! empty($validated['default_channels']) ? array_values(array_unique($validated['default_channels'])) : ['database'];
        $validated['is_active'] = $validated['is_active'] ?? true;
        $validated['is_system'] = false;
        $validated['created_by'] = $request->user()->id;
        $validated['updated_by'] = $request->user()->id;

        $template = NotificationTemplate::create($validated);

        $this->auditService->log(
            'notification_template_created',
            $template,
            null,
            ['code' => $template->code, 'category' => $template->category],
            sprintf('Created notification template "%s" (%s)', $template->name, $template->code)
        );

        return response()->json([
            'success' => true,
            'message' => 'Notification template created.',
            'data' => $template,
        ], 201);
    }

    public function updateTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        Gate::authorize('manage', $template);

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'category' => ['sometimes', 'required', 'string', Rule::in(array_keys(NotificationPreference::CATEGORIES))],
            'severity' => ['sometimes', 'required', 'string', 'in:info,success,warning,danger'],
            'title_template' => ['sometimes', 'required', 'string', 'max:255'],
            'body_template' => ['sometimes', 'required', 'string', 'max:3000'],
            'email_subject_template' => ['nullable', 'string', 'max:255'],
            'email_body_template' => ['nullable', 'string', 'max:5000'],
            'sms_template' => ['nullable', 'string', 'max:480'],
            'default_channels' => ['nullable', 'array'],
            'default_channels.*' => ['string', 'in:database,mail,sms'],
            'allowed_variables' => ['nullable', 'array'],
            'allowed_variables.*' => ['string', 'max:60', 'regex:/^[a-zA-Z0-9_]+$/'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $old = ['title_template' => $template->title_template, 'is_active' => $template->is_active];
        $validated['updated_by'] = $request->user()->id;
        $template->update($validated);

        $this->auditService->log(
            'notification_template_updated',
            $template,
            $old,
            ['title_template' => $template->title_template, 'is_active' => $template->is_active],
            sprintf('Updated notification template "%s" (%s)', $template->name, $template->code)
        );

        return response()->json([
            'success' => true,
            'message' => 'Notification template updated.',
            'data' => $template->fresh(),
        ]);
    }

    public function destroyTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        Gate::authorize('manage', $template);

        if ($template->is_system) {
            return response()->json([
                'message' => 'System notification templates cannot be deleted; deactivate the template instead.',
            ], 422);
        }

        $template->delete();

        $this->auditService->log(
            'notification_template_deleted',
            $template,
            ['code' => $template->code],
            null,
            sprintf('Deleted custom notification template "%s"', $template->code)
        );

        return response()->json(null, 204);
    }

    public function previewTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        Gate::authorize('viewAny', NotificationTemplate::class);

        $validated = $request->validate([
            'variables' => ['nullable', 'array'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $template->render($validated['variables'] ?? []),
        ]);
    }

    // ─── Targeted Announcements & Broadcasts ─────────────────────────────────

    public function announcementsIndex(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Announcement::class);

        $query = Announcement::with(['creator:id,name,username', 'publisher:id,name,username'])
            ->orderByDesc('id');

        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('target_scope') && $request->input('target_scope') !== 'all') {
            $query->where('target_scope', (string) $request->input('target_scope'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(fn ($q) => $q->where('title', 'like', "%{$term}%")->orWhere('body', 'like', "%{$term}%"));
        }

        $perPage = max(1, min(50, (int) $request->input('per_page', 15)));
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ]);
    }

    public function storeAnnouncement(Request $request): JsonResponse
    {
        Gate::authorize('manage', Announcement::class);

        $validated = $request->validate([
            'title' => ['required', 'string', 'min:3', 'max:200'],
            'body' => ['required', 'string', 'min:5', 'max:4000'],
            'category' => ['nullable', 'string', Rule::in(array_keys(NotificationPreference::CATEGORIES))],
            'severity' => ['nullable', 'string', 'in:info,success,warning,danger'],
            'target_scope' => ['required', 'string', 'in:all,roles,department,program,class_group'],
            'target_ids' => ['nullable', 'array'],
            'channels' => ['nullable', 'array'],
            'channels.*' => ['string', 'in:database,mail,sms'],
            'action_url' => ['nullable', 'string', 'max:255'],
            'is_pinned' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date', 'after:now'],
            'publish_now' => ['sometimes', 'boolean'],
        ]);

        $actionUrl = NotificationDispatchService::sanitizeActionUrl($validated['action_url'] ?? null);
        $channels = ! empty($validated['channels']) ? array_values(array_unique($validated['channels'])) : ['database'];

        $announcement = Announcement::create([
            'title' => trim($validated['title']),
            'body' => trim($validated['body']),
            'category' => $validated['category'] ?? 'system',
            'severity' => $validated['severity'] ?? 'info',
            'target_scope' => $validated['target_scope'],
            'target_ids' => $validated['target_scope'] === 'all' ? null : ($validated['target_ids'] ?? []),
            'channels' => $channels,
            'action_url' => $actionUrl,
            'status' => 'draft',
            'is_pinned' => (bool) ($validated['is_pinned'] ?? false),
            'expires_at' => $validated['expires_at'] ?? null,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        if (! empty($validated['publish_now'])) {
            $announcement = $this->dispatchService->publishAnnouncement($announcement, $request->user());
        } else {
            $this->auditService->log(
                'announcement_created',
                $announcement,
                null,
                ['title' => $announcement->title, 'target_scope' => $announcement->target_scope],
                sprintf('Created draft announcement "%s"', $announcement->title)
            );
        }

        return response()->json([
            'success' => true,
            'message' => $announcement->status === 'published'
                ? sprintf('Announcement published to %d recipient(s).', $announcement->recipients_count)
                : 'Draft announcement saved.',
            'data' => $announcement->fresh(['creator:id,name,username', 'publisher:id,name,username']),
        ], 201);
    }

    public function previewAnnouncementRecipients(Request $request): JsonResponse
    {
        Gate::authorize('manage', Announcement::class);

        $validated = $request->validate([
            'target_scope' => ['required', 'string', 'in:all,roles,department,program,class_group'],
            'target_ids' => ['nullable', 'array'],
        ]);

        $recipients = $this->dispatchService->resolveAnnouncementRecipients(
            $validated['target_scope'],
            $validated['target_ids'] ?? null
        );

        return response()->json([
            'success' => true,
            'data' => [
                'recipients_count' => $recipients->count(),
            ],
        ]);
    }

    public function publishAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        Gate::authorize('manage', $announcement);

        $published = $this->dispatchService->publishAnnouncement($announcement, $request->user());

        return response()->json([
            'success' => true,
            'message' => sprintf('Announcement published to %d recipient(s).', $published->recipients_count),
            'data' => $published,
        ]);
    }

    public function archiveAnnouncement(Request $request, Announcement $announcement): JsonResponse
    {
        Gate::authorize('manage', $announcement);

        $announcement->update([
            'status' => 'archived',
            'is_pinned' => false,
            'updated_by' => $request->user()->id,
        ]);

        $this->auditService->log(
            'announcement_archived',
            $announcement,
            null,
            ['status' => 'archived'],
            sprintf('Archived announcement "%s"', $announcement->title)
        );

        return response()->json([
            'success' => true,
            'message' => 'Announcement archived.',
            'data' => $announcement->fresh(),
        ]);
    }

    // ─── Multi-Channel Delivery & Failure Logs ───────────────────────────────

    public function deliveriesIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasPermission('notifications.view_deliveries')) {
            abort(403, 'Unauthorized to inspect notification delivery logs.');
        }

        $query = NotificationDelivery::with(['user:id,name,username,email', 'announcement:id,title'])
            ->orderByDesc('id');

        if ($request->filled('channel') && $request->input('channel') !== 'all') {
            $query->where('channel', (string) $request->input('channel'));
        }
        if ($request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('recipient_address', 'like', "%{$term}%")
                    ->orWhere('subject', 'like', "%{$term}%")
                    ->orWhere('template_code', 'like', "%{$term}%");
            });
        }

        $statusCounts = (clone $query)
            ->setEagerLoads([])
            ->reorder()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();
        $stats = [
            'total' => array_sum(array_map('intval', $statusCounts)),
            'sent' => (int) ($statusCounts['sent'] ?? 0),
            'failed' => (int) ($statusCounts['failed'] ?? 0),
            'skipped' => (int) ($statusCounts['skipped'] ?? 0),
        ];

        $perPage = max(1, min(100, (int) $request->input('per_page', 20)));
        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'stats' => $stats,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ]);
    }

    public function retryDelivery(Request $request, NotificationDelivery $delivery): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasAnyPermission(['notifications.broadcast', 'notifications.manage_templates'])) {
            abort(403, 'Unauthorized to retry notification deliveries.');
        }

        $retried = $this->dispatchService->retryDelivery($delivery, $user);

        return response()->json([
            'success' => true,
            'message' => sprintf('Delivery retry finished with status: %s.', $retried->status),
            'data' => $retried,
        ]);
    }
}
