<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreClassGroupRequest;
use App\Http\Requests\UpdateClassGroupRequest;
use App\Http\Requests\UpdateClassGroupStatusRequest;
use App\Http\Resources\ClassGroupResource;
use App\Models\ClassGroup;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Services\ClassService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ClassGroupController extends Controller
{
    public function __construct(private ClassService $classService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', ClassGroup::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,active,inactive'],
            'is_active' => ['nullable'],
            'all' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->classService->list($validated);

        return ClassGroupResource::collection($result['items'])
            ->additional([
                'success' => true,
                'message' => 'Classes retrieved successfully.',
                'stats' => $result['stats'],
            ]);
    }

    public function store(StoreClassGroupRequest $request): JsonResponse
    {
        $this->authorize('create', ClassGroup::class);

        $class = $this->classService->createClass($request->validated());

        return (new ClassGroupResource($class))
            ->additional(['success' => true, 'message' => 'Class created successfully.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, ClassGroup $classGroup): ClassGroupResource
    {
        $this->authorize('view', $classGroup);

        $detailed = $this->classService->loadDetails($classGroup);
        $user = $request->user();

        if (! $user->isSuperAdmin() && ! $user->hasAnyPermission(['students.view_all', 'classes.manage'])) {
            $isAssignedTeacher = $user->teacherProfile && TeacherAssignment::where('teacher_profile_id', $user->teacherProfile->id)
                ->where('class_group_id', $classGroup->id)
                ->where('status', 'active')
                ->exists();

            if (! $isAssignedTeacher) {
                $detailed->unsetRelation('activeStudents');
                $detailed->unsetRelation('historicalStudents');
            }
        }

        return (new ClassGroupResource($detailed))
            ->additional(['success' => true, 'message' => 'Class retrieved successfully.']);
    }

    public function update(UpdateClassGroupRequest $request, ClassGroup $classGroup): ClassGroupResource
    {
        $this->authorize('update', $classGroup);

        $updated = $this->classService->updateClass($classGroup, $request->validated());

        return (new ClassGroupResource($updated))
            ->additional(['success' => true, 'message' => 'Class updated successfully.']);
    }

    public function updateStatus(UpdateClassGroupStatusRequest $request, ClassGroup $classGroup): ClassGroupResource
    {
        $this->authorize('update', $classGroup);

        $isActive = (bool) $request->validated('is_active');
        $updated = $this->classService->setActiveStatus($classGroup, $isActive);

        return (new ClassGroupResource($updated))
            ->additional([
                'success' => true,
                'message' => $isActive
                    ? 'Class activated successfully.'
                    : 'Class deactivated successfully.',
            ]);
    }

    public function destroy(ClassGroup $classGroup): JsonResponse
    {
        $this->authorize('delete', $classGroup);

        try {
            $this->classService->deleteClass($classGroup);
        } catch (ValidationException $e) {
            $errors = $e->errors();
            $reason = $errors['reason'][0] ?? $e->getMessage();
            $fieldError = $errors['class'][0] ?? $reason;

            return response()->json([
                'success' => false,
                'message' => $reason,
                'errors' => ['class' => [$fieldError]],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Class deleted successfully.',
        ]);
    }

    public function addStudent(Request $request, ClassGroup $classGroup): JsonResponse
    {
        $this->authorize('update', $classGroup);
        $request->validate(['student_profile_id' => 'required|integer|exists:student_profiles,id']);
        $student = StudentProfile::findOrFail($request->integer('student_profile_id'));

        $updated = $this->classService->addStudentToClass($classGroup, $student, $request->user());

        return (new ClassGroupResource($updated))
            ->additional(['success' => true, 'message' => 'Student added to class successfully.'])
            ->response()
            ->setStatusCode(200);
    }

    public function removeStudent(Request $request, ClassGroup $classGroup): JsonResponse
    {
        $this->authorize('update', $classGroup);
        $request->validate(['student_profile_id' => 'required|integer|exists:student_profiles,id']);
        $student = StudentProfile::findOrFail($request->integer('student_profile_id'));

        $updated = $this->classService->removeStudentFromClass($classGroup, $student, 'dropped', $request->user());

        return (new ClassGroupResource($updated))
            ->additional(['success' => true, 'message' => 'Student removed from class successfully.'])
            ->response()
            ->setStatusCode(200);
    }
}
