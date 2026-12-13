<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\TeacherAssignmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTeacherAssignmentRequest;
use App\Http\Requests\UpdateTeacherAssignmentRequest;
use App\Http\Resources\TeacherAssignmentResource;
use App\Models\TeacherAssignment;
use App\Services\TeacherAssignmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TeacherAssignmentController extends Controller
{
    public function __construct(private TeacherAssignmentService $assignmentService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', TeacherAssignment::class);

        $result = $this->assignmentService->list($request->all(), $request->user());

        return TeacherAssignmentResource::collection($result['items'])->additional([
            'success' => true,
            'message' => 'Assignments retrieved successfully.',
            'stats' => $result['stats'],
        ]);
    }

    public function eligibleTeachers(Request $request): JsonResponse
    {
        $this->authorize('create', TeacherAssignment::class);

        $teachers = $this->assignmentService->getEligibleTeachers($request->all());

        return response()->json([
            'success' => true,
            'message' => 'Eligible teachers retrieved successfully.',
            'data' => $teachers,
        ]);
    }

    public function store(StoreTeacherAssignmentRequest $request): JsonResponse
    {
        $this->authorize('create', TeacherAssignment::class);

        $assignment = $this->assignmentService->assignTeacher($request->validated(), $request->user());

        return (new TeacherAssignmentResource($assignment))
            ->additional(['success' => true, 'message' => 'Teacher assigned successfully.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, TeacherAssignment $teacherAssignment): JsonResponse
    {
        $this->authorize('view', $teacherAssignment);

        $details = $this->assignmentService->loadDetails($teacherAssignment);
        $user = $request->user();
        $canManageAll = $user->isSuperAdmin() || $user->hasAnyPermission(['teacher_assignments.view', 'teacher_assignments.manage']);

        $slotHistory = $details['slot_history'];
        if (! $canManageAll) {
            $ownEmpNo = $user->teacherProfile?->employee_number;
            $slotHistory = collect($slotHistory)
                ->filter(fn ($row) => ($row['employee_number'] ?? null) === $ownEmpNo)
                ->values()
                ->all();
        }

        return response()->json([
            'success' => true,
            'message' => 'Teacher assignment details retrieved successfully.',
            'data' => array_merge(
                (new TeacherAssignmentResource($details['assignment']))->resolve(),
                [
                    'slot_history' => $slotHistory,
                    'audit_logs' => $canManageAll ? $details['audit_logs'] : [],
                    'dependency_counts' => $details['dependency_counts'],
                ]
            ),
        ]);
    }

    public function history(Request $request, TeacherAssignment $teacherAssignment): JsonResponse
    {
        $this->authorize('view', $teacherAssignment);

        $history = $this->assignmentService->getHistory($teacherAssignment);
        $user = $request->user();
        $canManageAll = $user->isSuperAdmin() || $user->hasAnyPermission(['teacher_assignments.view', 'teacher_assignments.manage']);

        $slotHistory = $history['slot_history'];
        if (! $canManageAll) {
            $ownEmpNo = $user->teacherProfile?->employee_number;
            $slotHistory = collect($slotHistory)
                ->filter(fn ($row) => ($row['employee_number'] ?? null) === $ownEmpNo)
                ->values()
                ->all();
        }

        return response()->json([
            'success' => true,
            'message' => 'Teacher assignment history retrieved successfully.',
            'data' => [
                'assignment' => (new TeacherAssignmentResource($history['assignment']))->resolve(),
                'slot_history' => $slotHistory,
                'audit_logs' => $canManageAll ? $history['audit_logs'] : [],
                'dependency_counts' => $history['dependency_counts'],
            ],
        ]);
    }

    public function update(UpdateTeacherAssignmentRequest $request, TeacherAssignment $teacherAssignment)
    {
        $this->authorize('update', $teacherAssignment);

        $updated = $this->assignmentService->updateAssignment($teacherAssignment, $request->validated(), $request->user());

        return (new TeacherAssignmentResource($updated))
            ->additional(['success' => true, 'message' => 'Teacher assignment updated successfully.']);
    }

    public function updateStatus(Request $request, TeacherAssignment $teacherAssignment)
    {
        $this->authorize('update', $teacherAssignment);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(TeacherAssignmentStatus::values())],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->assignmentService->setStatus(
            $teacherAssignment,
            $validated['status'],
            $validated['notes'] ?? null,
            $request->user()
        );

        return (new TeacherAssignmentResource($updated))
            ->additional(['success' => true, 'message' => 'Teacher assignment status updated successfully.']);
    }

    public function destroy(TeacherAssignment $teacherAssignment): JsonResponse
    {
        $this->authorize('delete', $teacherAssignment);

        $this->assignmentService->removeAssignment($teacherAssignment);

        return response()->json([
            'success' => true,
            'message' => 'Assignment removed successfully.',
        ]);
    }
}
