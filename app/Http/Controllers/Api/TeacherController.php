<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTeacherRequest;
use App\Http\Requests\UpdateTeacherRequest;
use App\Http\Resources\TeacherResource;
use App\Models\Assessment;
use App\Models\AttendanceSession;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Services\TeacherService;
use App\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherController extends Controller
{
    use ApiResponse, AuthorizesRequests;

    protected $teacherService;

    public function __construct(TeacherService $teacherService)
    {
        $this->teacherService = $teacherService;
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', TeacherProfile::class);
        $query = TeacherProfile::with(['user', 'departments']);
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($sq) use ($search) {
                $sq->where('employee_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
            });
        }
        if ($request->filled('department_id')) {
            $query->whereHas('departments', function ($q) use ($request) {
                $q->where('departments.id', $request->department_id);
            });
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        $perPage = max(1, min(100, (int) $request->get('per_page', 15)));
        $teachers = $query->paginate($perPage);

        return TeacherResource::collection($teachers);
    }

    public function store(StoreTeacherRequest $request)
    {
        $this->authorize('create', TeacherProfile::class);
        $teacher = $this->teacherService->createTeacher($request->validated());

        return $this->successResponse(new TeacherResource($teacher), 'Teacher created successfully', 201);
    }

    public function show(TeacherProfile $teacher)
    {
        $this->authorize('view', $teacher);

        return $this->successResponse(new TeacherResource($teacher->load(['user', 'departments'])));
    }

    public function update(UpdateTeacherRequest $request, TeacherProfile $teacher)
    {
        $this->authorize('update', $teacher);
        $updated = $this->teacherService->updateTeacher($teacher, $request->validated(), $request->user());

        return $this->successResponse(new TeacherResource($updated), 'Teacher updated successfully');
    }

    public function destroy(TeacherProfile $teacher)
    {
        $this->authorize('delete', $teacher);

        DB::transaction(function () use ($teacher) {
            $locked = TeacherProfile::whereKey($teacher->id)->lockForUpdate()->firstOrFail();

            $hasAssignments = TeacherAssignment::withTrashed()
                ->where('teacher_profile_id', $locked->id)
                ->exists();
            $hasAttendance = AttendanceSession::whereHas('teacherAssignment', fn ($q) => $q->withTrashed()->where('teacher_profile_id', $locked->id))->exists();
            $hasAssessments = Assessment::whereHas('teacherAssignment', fn ($q) => $q->withTrashed()->where('teacher_profile_id', $locked->id))->exists();
            $hasTimetable = TimetableEntry::whereHas('teacherAssignment', fn ($q) => $q->withTrashed()->where('teacher_profile_id', $locked->id))->exists();

            if ($hasAssignments || $hasAttendance || $hasAssessments || $hasTimetable) {
                throw ValidationException::withMessages([
                    'teacher' => 'Cannot delete a teacher profile with teaching assignment or academic history. Set status to Terminated or On Leave instead.',
                ]);
            }

            $locked->departments()->detach();
            if ($locked->user_id) {
                $linkedUser = \App\Models\User::whereKey($locked->user_id)->lockForUpdate()->first();
                if ($linkedUser) {
                    $linkedUser->update(['is_active' => false]);
                    $linkedUser->tokens()->delete();
                }
            }
            $locked->delete();
        });

        return $this->successResponse(null, 'Teacher deleted successfully');
    }
}
