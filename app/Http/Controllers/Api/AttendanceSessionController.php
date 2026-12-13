<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Attendance\BulkUpdateAttendanceRequest;
use App\Http\Requests\Attendance\CreateAttendanceSessionRequest;
use App\Http\Resources\AttendanceSessionResource;
use App\Models\AttendanceSession;
use App\Models\TeacherAssignment;
use App\Services\AttendanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceSessionController extends Controller
{
    public function __construct(private AttendanceService $service) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', AttendanceSession::class);
        $user = $request->user();

        $query = AttendanceSession::with([
            'teacherAssignment.unit:id,code,name',
            'teacherAssignment.classGroup:id,code,name,program_id',
            'teacherAssignment.teacherProfile:id,employee_number,first_name,last_name',
            'teacherAssignment.semester:id,code,name,academic_year_id',
            'teacherAssignment.academicYear:id,code,name',
        ])->withCount([
            'records',
            'records as present_count' => fn ($q) => $q->where('status', 'present'),
            'records as late_count' => fn ($q) => $q->where('status', 'late'),
            'records as excused_count' => fn ($q) => $q->where('status', 'excused'),
            'records as absent_count' => fn ($q) => $q->where('status', 'absent'),
        ]);

        if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.view_all')) {
            if (! $user->teacherProfile) {
                return AttendanceSessionResource::collection(collect());
            }

            $query->whereHas('teacherAssignment', function ($q) use ($user) {
                $q->where('teacher_profile_id', $user->teacherProfile->id);
            });
        } elseif ($request->filled('teacher_profile_id')) {
            $tId = (int) $request->input('teacher_profile_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('teacher_profile_id', $tId));
        }

        if ($request->filled('teacher_assignment_id')) {
            $query->where('teacher_assignment_id', (int) $request->input('teacher_assignment_id'));
        }
        if ($request->filled('academic_year_id')) {
            $ayId = (int) $request->input('academic_year_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('academic_year_id', $ayId));
        }
        if ($request->filled('semester_id')) {
            $semId = (int) $request->input('semester_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('semester_id', $semId));
        }
        if ($request->filled('class_group_id')) {
            $clsId = (int) $request->input('class_group_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('class_group_id', $clsId));
        }
        if ($request->filled('unit_id')) {
            $uId = (int) $request->input('unit_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('unit_id', $uId));
        }
        if ($request->filled('date_from')) {
            $query->whereDate('session_date', '>=', (string) $request->input('date_from'));
        }
        if ($request->filled('date_to')) {
            $query->whereDate('session_date', '<=', (string) $request->input('date_to'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->where('topic', 'like', "%{$term}%")
                    ->orWhereHas('teacherAssignment.unit', fn ($uq) => $uq->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))
                    ->orWhereHas('teacherAssignment.classGroup', fn ($cq) => $cq->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))
                    ->orWhereHas('teacherAssignment.teacherProfile', fn ($tq) => $tq->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%")->orWhere('employee_number', 'like', "%{$term}%"));
            });
        }

        $query->orderByDesc('session_date')->orderByDesc('start_time')->orderByDesc('id');

        if ($request->filled('per_page')) {
            $perPage = max(1, min(100, (int) $request->input('per_page')));

            return AttendanceSessionResource::collection($query->paginate($perPage))
                ->additional([
                    'min_attendance_percentage' => AttendanceService::getMinAttendanceThreshold(),
                    'edit_window_hours' => AttendanceSession::resolvedEditWindowHours(),
                ]);
        }

        return AttendanceSessionResource::collection($query->get());
    }

    public function store(CreateAttendanceSessionRequest $request)
    {
        $this->authorize('create', AttendanceSession::class);
        $session = $this->service->createSession($request->validated(), $request->user());

        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Session created.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(AttendanceSession $attendanceSession)
    {
        $this->authorize('view', $attendanceSession);

        return new AttendanceSessionResource($attendanceSession->load([
            'records.student',
            'teacherAssignment.unit',
            'teacherAssignment.classGroup',
            'teacherAssignment.teacherProfile',
        ]));
    }

    public function update(Request $request, AttendanceSession $attendanceSession)
    {
        $this->authorize('update', $attendanceSession);

        $validated = $request->validate([
            'session_date' => ['sometimes', 'required', 'date'],
            'start_time' => ['sometimes', 'required', 'string', 'max:8'],
            'end_time' => ['sometimes', 'required', 'string', 'max:8'],
            'topic' => ['nullable', 'string', 'max:255'],
        ]);

        $session = $this->service->updateSession($attendanceSession, $validated, $request->user());

        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Attendance session updated successfully.']);
    }

    public function updateRecords(BulkUpdateAttendanceRequest $request, AttendanceSession $attendanceSession)
    {
        $this->authorize('update', $attendanceSession);

        $validated = $request->validated();
        $session = $this->service->updateBulkRecords(
            $attendanceSession,
            $validated['records'],
            $request->user(),
            $validated['override_reason'] ?? null
        );

        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Attendance updated successfully.']);
    }

    public function syncRoster(Request $request, AttendanceSession $attendanceSession)
    {
        $this->authorize('update', $attendanceSession);

        $outcome = $this->service->syncRoster($attendanceSession, $request->user());

        return (new AttendanceSessionResource($outcome['session']))
            ->additional([
                'success' => true,
                'added_count' => $outcome['added_count'],
                'message' => $outcome['added_count'] > 0
                    ? sprintf('Added %d newly eligible student(s) to the session roster.', $outcome['added_count'])
                    : 'Session roster is already up to date.',
            ]);
    }

    public function lock(Request $request, AttendanceSession $attendanceSession)
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
            abort(403, 'Only authorized administrators can manually lock attendance sessions.');
        }

        $session = $this->service->lockSession($attendanceSession, $user);

        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Attendance session locked.']);
    }

    public function unlock(Request $request, AttendanceSession $attendanceSession)
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
            abort(403, 'Only authorized administrators can unlock attendance sessions.');
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $session = $this->service->unlockSession($attendanceSession, $user, (string) $validated['reason']);

        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Attendance session unlocked for authorized updates.']);
    }

    public function assignmentSummary(Request $request, TeacherAssignment $teacherAssignment): JsonResponse
    {
        $user = $request->user();
        $canViewAll = $user->isSuperAdmin() || $user->hasPermission('attendance.view_all');

        if (! $canViewAll) {
            if (! $user->teacherProfile || (int) $user->teacherProfile->id !== (int) $teacherAssignment->teacher_profile_id) {
                abort(403, 'Unauthorized to view attendance summary for this assignment.');
            }
        }

        return response()->json([
            'success' => true,
            'data' => $this->service->getAssignmentSummary($teacherAssignment),
        ]);
    }
}
