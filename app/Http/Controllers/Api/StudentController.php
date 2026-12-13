<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Resources\StudentResource;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Services\StudentService;
use App\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;

class StudentController extends Controller
{
    use ApiResponse, AuthorizesRequests;

    protected $studentService;

    public function __construct(StudentService $studentService)
    {
        $this->studentService = $studentService;
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', StudentProfile::class);
        $user = $request->user();
        $perPage = max(1, min(100, (int) $request->get('per_page', 15)));
        $query = StudentProfile::with(['program', 'intake', 'user']);

        // Enforce strict teacher scope when caller only holds students.view_assigned (not students.view_all)
        if (! $user->hasPermission('students.view_all')) {
            $teacher = $user->teacherProfile;
            if (! $teacher) {
                return StudentResource::collection($query->whereRaw('1 = 0')->paginate($perPage));
            }
            $assignedClassIds = TeacherAssignment::where('teacher_profile_id', $teacher->id)
                ->where('status', 'active')
                ->pluck('class_group_id')
                ->filter()
                ->unique()
                ->all();
            if (empty($assignedClassIds)) {
                return StudentResource::collection($query->whereRaw('1 = 0')->paginate($perPage));
            }
            $query->whereHas('classes', function ($q) use ($assignedClassIds) {
                $q->whereIn('classes.id', $assignedClassIds)
                    ->where('class_student.status', 'active');
            });
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($sq) use ($search) {
                $sq->where('admission_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%");
            });
        }
        if ($request->filled('program_id')) {
            $query->where('program_id', $request->program_id);
        }
        if ($request->filled('intake_id')) {
            $query->where('intake_id', $request->intake_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        $students = $query->paginate($perPage);

        return StudentResource::collection($students);
    }

    public function store(StoreStudentRequest $request)
    {
        $this->authorize('create', StudentProfile::class);
        $student = $this->studentService->createStudent($request->validated(), $request->user());

        return $this->successResponse(new StudentResource($student), 'Student created successfully', 201);
    }

    public function show(StudentProfile $student)
    {
        $this->authorize('view', $student);

        return $this->successResponse(new StudentResource($student->load(['user', 'program', 'intake', 'guardians'])));
    }

    public function update(UpdateStudentRequest $request, StudentProfile $student)
    {
        $this->authorize('update', $student);
        $updated = $this->studentService->updateStudent($student, $request->validated(), $request->user());

        return $this->successResponse(new StudentResource($updated), 'Student updated successfully');
    }

    public function destroy(StudentProfile $student)
    {
        $this->authorize('delete', $student);
        $this->studentService->deleteStudent($student);

        return $this->successResponse(null, 'Student deleted successfully');
    }
}
