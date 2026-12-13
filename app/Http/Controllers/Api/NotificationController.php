<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\NotificationDispatchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    public function __construct(protected NotificationDispatchService $dispatchService) {}

    /**
     * List paginated notifications for the authenticated user.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['nullable', 'string', 'in:all,unread,read'],
            'category' => ['nullable', 'string', 'max:50'],
            'severity' => ['nullable', 'string', 'in:all,info,success,warning,danger,error'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $user = $request->user();
        $status = $validated['status'] ?? 'all';
        $category = $validated['category'] ?? null;
        $severity = $validated['severity'] ?? null;
        $search = isset($validated['search']) ? trim((string) $validated['search']) : '';
        $perPage = (int) ($validated['per_page'] ?? 15);

        $query = $user->notifications()->latest();

        if ($status === 'unread') {
            $query->whereNull('read_at');
        } elseif ($status === 'read') {
            $query->whereNotNull('read_at');
        }

        if ($category && $category !== 'all') {
            $query->where('data->category', $category);
        }

        if ($severity && $severity !== 'all') {
            $query->where('data->severity', $severity);
        }

        if ($search !== '') {
            $query->where('data', 'like', "%{$search}%");
        }

        $paginator = $query->paginate($perPage);
        $paginator->through(fn (DatabaseNotification $notification) => $this->formatNotification($notification));

        return response()->json(array_merge(
            $paginator->toArray(),
            ['unread_count' => $user->unreadNotifications()->count()]
        ));
    }

    /**
     * Retrieve a single notification owned by the authenticated user.
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $notification = $this->resolveOwnedNotificationOrFail($request, $id);

        return response()->json([
            'data' => $this->formatNotification($notification),
        ]);
    }

    /**
     * Return unread notification count for the authenticated user.
     */
    public function unreadCount(Request $request): JsonResponse
    {
        $count = $request->user()->unreadNotifications()->count();

        return response()->json(['count' => $count]);
    }

    /**
     * Mark a single notification owned by the authenticated user as read.
     */
    public function markAsRead(Request $request, string $id): JsonResponse
    {
        $notification = $this->resolveOwnedNotificationOrFail($request, $id);

        if (is_null($notification->read_at)) {
            $notification->markAsRead();
            $notification->refresh();
        }

        return response()->json([
            'message' => 'Marked as read',
            'data' => $this->formatNotification($notification),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * Mark a single notification owned by the authenticated user back to unread.
     */
    public function markAsUnread(Request $request, string $id): JsonResponse
    {
        $notification = $this->resolveOwnedNotificationOrFail($request, $id);

        if (! is_null($notification->read_at)) {
            $notification->forceFill(['read_at' => null])->save();
            $notification->refresh();
        }

        return response()->json([
            'message' => 'Marked as unread',
            'data' => $this->formatNotification($notification),
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * Mark all unread notifications for the authenticated user as read.
     */
    public function markAllAsRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'message' => 'All marked as read',
            'unread_count' => 0,
        ]);
    }

    /**
     * Delete a single notification owned by the authenticated user.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $notification = $this->resolveOwnedNotificationOrFail($request, $id);
        $notification->delete();

        return response()->json([
            'message' => 'Notification deleted.',
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * Clear all read notifications owned by the authenticated user.
     */
    public function clearRead(Request $request): JsonResponse
    {
        $deleted = $request->user()->readNotifications()->delete();

        return response()->json([
            'message' => sprintf('Cleared %d read notification(s).', $deleted),
            'deleted_count' => $deleted,
            'unread_count' => $request->user()->unreadNotifications()->count(),
        ]);
    }

    /**
     * Retrieve self-scoped notification channel preferences for the authenticated user.
     */
    public function preferences(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'preferences' => $this->dispatchService->getPreferencesForUser($request->user()),
                'channels' => $this->dispatchService->getGlobalChannelConfig(),
            ],
        ]);
    }

    /**
     * Update self-scoped notification channel preferences for the authenticated user.
     */
    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preferences' => ['required', 'array', 'min:1'],
            'preferences.*.category' => ['required', 'string', 'max:50'],
            'preferences.*.in_app_enabled' => ['required', 'boolean'],
            'preferences.*.email_enabled' => ['required', 'boolean'],
            'preferences.*.sms_enabled' => ['required', 'boolean'],
        ]);

        $updated = $this->dispatchService->updatePreferencesForUser($request->user(), $validated['preferences']);

        return response()->json([
            'success' => true,
            'message' => 'Notification preferences saved.',
            'data' => [
                'preferences' => $updated,
                'channels' => $this->dispatchService->getGlobalChannelConfig(),
            ],
        ]);
    }

    /**
     * Retrieve active non-expired institutional announcements targeted to the authenticated user.
     */
    public function activeAnnouncements(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['roles', 'studentProfile.program', 'teacherProfile']);
        $items = $this->dispatchService->activeAnnouncementsForUser($user);

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    /**
     * Enforce strict ownership on single-notification operations.
     */
    protected function resolveOwnedNotificationOrFail(Request $request, string $id): DatabaseNotification
    {
        /** @var DatabaseNotification|null $notification */
        $notification = $request->user()->notifications()->where('id', $id)->first();

        if ($notification) {
            return $notification;
        }

        if (DatabaseNotification::whereKey($id)->exists()) {
            abort(403, 'You are not authorized to access this notification.');
        }

        abort(404, 'Notification not found.');
    }

    /**
     * Normalize database notification payload consistently for frontend consumption.
     *
     * @return array<string, mixed>
     */
    protected function formatNotification(DatabaseNotification $notification): array
    {
        $payload = is_array($notification->data) ? $notification->data : [];

        return [
            'id' => $notification->id,
            'type' => $notification->type,
            'title' => $payload['title'] ?? 'System Notification',
            'message' => $payload['message'] ?? '',
            'category' => $payload['category'] ?? 'system',
            'severity' => $payload['severity'] ?? 'info',
            'action_url' => $payload['action_url'] ?? null,
            'meta' => $payload['meta'] ?? [],
            'data' => $payload,
            'read_at' => $notification->read_at?->toIso8601String(),
            'is_read' => ! is_null($notification->read_at),
            'created_at' => $notification->created_at?->toIso8601String(),
            'updated_at' => $notification->updated_at?->toIso8601String(),
        ];
    }
}
