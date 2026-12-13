<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExamPaperStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreRoomRequest;
use App\Http\Requests\UpdateRoomRequest;
use App\Models\ExamPaper;
use App\Models\Room;
use App\Models\TimetableEntry;
use App\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class RoomController extends Controller
{
    public function __construct(protected AuditService $auditService) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Room::class);

        $user = $request->user();
        $isManager = $user->isSuperAdmin() || $user->hasAnyPermission(['rooms.manage', 'timetable.manage', 'exams.manage_papers', 'examinations.manage']);

        $query = Room::query()
            ->withCount([
                'timetableEntries as active_timetable_entries_count' => fn ($q) => $q->activeSchedule()->whereHas('teacherAssignment', fn ($aq) => $aq->where('status', TeacherAssignmentStatus::ACTIVE->value)),
                'examPapers as scheduled_exam_papers_count' => fn ($q) => $q->whereNotIn('status', [ExamPaperStatus::CANCELLED->value, ExamPaperStatus::COMPLETED->value]),
            ]);

        if (! $isManager) {
            $query->where('is_active', true);
        } elseif ($request->filled('is_active') && $request->input('is_active') !== 'all') {
            $query->where('is_active', filter_var($request->input('is_active'), FILTER_VALIDATE_BOOLEAN));
        }

        if ($request->filled('type') && $request->input('type') !== 'all') {
            $query->where('type', (string) $request->input('type'));
        }

        if ($request->filled('min_capacity') && is_numeric($request->input('min_capacity'))) {
            $query->where('capacity', '>=', (int) $request->input('min_capacity'));
        }

        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('building', 'like', "%{$term}%")
                    ->orWhere('type', 'like', "%{$term}%");
            });
        }

        $query->orderBy('name');

        if ($request->filled('per_page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page')));
            $paginator = $query->paginate($perPage);

            return response()->json([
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

        return response()->json(['data' => $query->get()]);
    }

    public function store(StoreRoomRequest $request): JsonResponse
    {
        Gate::authorize('create', Room::class);

        $data = $request->validated();
        $data['is_active'] = $data['is_active'] ?? true;
        $data['created_by'] = $request->user()->id;
        $data['updated_by'] = $request->user()->id;

        $room = Room::create($data);

        return response()->json(['data' => $room], 201);
    }

    public function show(Room $room): JsonResponse
    {
        Gate::authorize('view', $room);

        $room->loadCount([
            'timetableEntries as active_timetable_entries_count' => fn ($q) => $q->activeSchedule(),
            'examPapers as scheduled_exam_papers_count' => fn ($q) => $q->whereNotIn('status', [ExamPaperStatus::CANCELLED->value, ExamPaperStatus::COMPLETED->value]),
        ]);

        return response()->json(['data' => $room]);
    }

    public function update(UpdateRoomRequest $request, Room $room): JsonResponse
    {
        Gate::authorize('update', $room);

        $validated = $request->validated();
        $actor = $request->user();

        $updated = DB::transaction(function () use ($room, $validated, $actor) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();

            $activeEntries = TimetableEntry::with('teacherAssignment:id,class_group_id,status')
                ->where('room_id', $locked->id)
                ->activeSchedule()
                ->whereHas('teacherAssignment', fn ($q) => $q->where('status', TeacherAssignmentStatus::ACTIVE->value))
                ->get();

            $activeExamsCount = ExamPaper::where('room_id', $locked->id)
                ->whereNotIn('status', [ExamPaperStatus::CANCELLED->value, ExamPaperStatus::COMPLETED->value])
                ->count();

            // Block deactivating room while scheduled timetable entries or active exam papers depend on it
            if (array_key_exists('is_active', $validated) && ! $validated['is_active'] && $locked->is_active) {
                if ($activeEntries->isNotEmpty() || $activeExamsCount > 0) {
                    throw ValidationException::withMessages([
                        'is_active' => sprintf(
                            'Cannot deactivate room %s while %d active timetable slot(s) and %d scheduled exam paper(s) are assigned to it.',
                            $locked->name,
                            $activeEntries->count(),
                            $activeExamsCount
                        ),
                    ]);
                }
            }

            // Block shrinking capacity below any currently scheduled cohort's active enrolled student count
            if (array_key_exists('capacity', $validated) && (int) $validated['capacity'] < (int) $locked->capacity && $activeEntries->isNotEmpty()) {
                $classIds = $activeEntries->pluck('teacherAssignment.class_group_id')->filter()->unique()->values()->all();
                if ($classIds !== []) {
                    $maxEnrolled = (int) DB::table('class_student')
                        ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
                        ->selectRaw('COUNT(*) as cnt')
                        ->whereIn('class_student.class_group_id', $classIds)
                        ->where('class_student.status', 'active')
                        ->whereNull('student_profiles.deleted_at')
                        ->groupBy('class_student.class_group_id')
                        ->orderByDesc('cnt')
                        ->value('cnt');

                    if ((int) $validated['capacity'] < $maxEnrolled) {
                        throw ValidationException::withMessages([
                            'capacity' => sprintf(
                                'Cannot reduce room %s capacity to %d because a scheduled class using this room has %d active enrolled student(s).',
                                $locked->name,
                                (int) $validated['capacity'],
                                $maxEnrolled
                            ),
                        ]);
                    }
                }
            }

            $oldActive = (bool) $locked->is_active;
            $validated['updated_by'] = $actor->id;
            $locked->update($validated);

            if (array_key_exists('is_active', $validated) && $oldActive !== (bool) $validated['is_active']) {
                $this->auditService->log(
                    $validated['is_active'] ? 'room_activated' : 'room_deactivated',
                    $locked,
                    ['is_active' => $oldActive],
                    ['is_active' => (bool) $validated['is_active']],
                    sprintf('%s room %s', $validated['is_active'] ? 'Activated' : 'Deactivated', $locked->name)
                );
            }

            return $locked->fresh();
        });

        return response()->json(['data' => $updated]);
    }

    public function destroy(Request $request, Room $room): JsonResponse
    {
        Gate::authorize('delete', $room);

        DB::transaction(function () use ($room) {
            $locked = Room::whereKey($room->id)->lockForUpdate()->firstOrFail();

            $activeEntriesCount = TimetableEntry::where('room_id', $locked->id)
                ->activeSchedule()
                ->count();

            $activeExamsCount = ExamPaper::where('room_id', $locked->id)
                ->whereNotIn('status', [ExamPaperStatus::CANCELLED->value])
                ->count();

            if ($activeEntriesCount > 0 || $activeExamsCount > 0) {
                throw ValidationException::withMessages([
                    'room' => sprintf(
                        'Cannot delete room %s while %d timetable slot(s) and %d examination paper(s) reference it. Reassign or archive those schedules first.',
                        $locked->name,
                        $activeEntriesCount,
                        $activeExamsCount
                    ),
                ]);
            }

            $locked->delete();
        });

        return response()->json(null, 204);
    }
}
