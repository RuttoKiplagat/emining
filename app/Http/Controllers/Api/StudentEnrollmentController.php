<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreStudentEnrollmentRequest;
use App\Http\Requests\UpdateStudentEnrollmentRequest;
use App\Http\Resources\StudentEnrollmentResource;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Services\StudentEnrollmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StudentEnrollmentController extends Controller
{
    public function __construct(private StudentEnrollmentService $enrollmentService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', StudentEnrollment::class);

        $result = $this->enrollmentService->list($request->all(), $request->user());

        return StudentEnrollmentResource::collection($result['items'])->additional([
            'success' => true,
            'message' => 'Student enrollments retrieved successfully.',
            'stats' => $result['stats'],
        ]);
    }

    public function eligibleStudents(Request $request): JsonResponse
    {
        $this->authorize('create', StudentEnrollment::class);

        $students = $this->enrollmentService->getEligibleStudents($request->all());

        return response()->json([
            'success' => true,
            'message' => 'Eligible students retrieved successfully.',
            'data' => $students,
        ]);
    }

    public function store(StoreStudentEnrollmentRequest $request): JsonResponse
    {
        $this->authorize('create', StudentEnrollment::class);

        $enrollment = $this->enrollmentService->enrollStudent($request->validated(), $request->user());

        return (new StudentEnrollmentResource($enrollment))
            ->additional([
                'success' => true,
                'message' => 'Student enrolled successfully.',
            ])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $this->authorize('view', $enrollment);

        $details = $this->enrollmentService->loadDetails($enrollment);
        $user = $request->user();
        $canViewAudit = $user->isSuperAdmin() || $user->hasAnyPermission(['enrollments.manage', 'audit.view']);
        $canViewRegs = $user->isSuperAdmin()
            || $user->hasAnyPermission(['enrollments.manage', 'registrations.view_all', 'registrations.manage'])
            || ($user->studentProfile && (int) $user->studentProfile->id === (int) $enrollment->student_profile_id);

        return response()->json([
            'success' => true,
            'message' => 'Enrollment details retrieved successfully.',
            'data' => array_merge(
                (new StudentEnrollmentResource($details['enrollment']))->resolve(),
                [
                    'enrollment_history' => $details['enrollment_history'],
                    'status_history' => $canViewAudit ? $details['status_history'] : [],
                    'class_history' => $details['class_history'],
                    'unit_registrations' => $canViewRegs ? $details['unit_registrations'] : [],
                    'audit_logs' => $canViewAudit ? $details['audit_logs'] : [],
                ]
            ),
        ]);
    }

    public function history(Request $request, StudentEnrollment $enrollment): JsonResponse
    {
        $this->authorize('view', $enrollment);

        $history = $this->enrollmentService->getHistory($enrollment);
        $user = $request->user();
        $canViewAudit = $user->isSuperAdmin() || $user->hasAnyPermission(['enrollments.manage', 'audit.view']);
        if (! $canViewAudit) {
            $history['audit_logs'] = [];
            $history['status_history'] = [];
        }

        return response()->json([
            'success' => true,
            'message' => 'Enrollment history retrieved successfully.',
            'data' => $history,
        ]);
    }

    public function studentHistory(Request $request, StudentProfile $student): JsonResponse
    {
        $this->authorize('viewAny', StudentEnrollment::class);

        $user = $request->user();
        $canViewAll = $user->isSuperAdmin()
            || $user->hasAnyPermission(['enrollments.view', 'enrollments.manage']);

        if (! $canViewAll) {
            if (! $user->studentProfile || (int) $user->studentProfile->id !== (int) $student->id) {
                abort(403, 'Unauthorized. You can only view your own enrollment history.');
            }
        }

        $history = $this->enrollmentService->getStudentHistory($student);
        $canViewAudit = $user->isSuperAdmin() || $user->hasAnyPermission(['enrollments.manage', 'audit.view']);

        return response()->json([
            'success' => true,
            'message' => 'Student enrollment history retrieved successfully.',
            'data' => [
                'student' => $history['student'],
                'enrollments' => StudentEnrollmentResource::collection($history['enrollments'])->resolve(),
                'status_history' => $canViewAudit ? $history['status_history'] : [],
            ],
        ]);
    }

    public function update(UpdateStudentEnrollmentRequest $request, StudentEnrollment $enrollment)
    {
        $this->authorize('update', $enrollment);

        $updated = $this->enrollmentService->updateEnrollment($enrollment, $request->validated(), $request->user());

        return (new StudentEnrollmentResource($updated))->additional([
            'success' => true,
            'message' => 'Enrollment updated successfully.',
        ]);
    }

    public function updateStatus(Request $request, StudentEnrollment $enrollment)
    {
        $this->authorize('update', $enrollment);

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in(EnrollmentStatus::values())],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $updated = $this->enrollmentService->updateStatus(
            $enrollment,
            $validated['status'],
            $validated['remarks'] ?? null,
            $request->user()
        );

        return (new StudentEnrollmentResource($updated))->additional([
            'success' => true,
            'message' => 'Enrollment status updated successfully.',
        ]);
    }

    public function destroy(StudentEnrollment $enrollment): JsonResponse
    {
        $this->authorize('delete', $enrollment);

        $this->enrollmentService->deleteEnrollment($enrollment);

        return response()->json([
            'success' => true,
            'message' => 'Enrollment deleted successfully.',
        ]);
    }
}
