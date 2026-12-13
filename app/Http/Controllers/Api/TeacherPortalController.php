<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ExamPaperResource;
use App\Models\ExamPaper;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\ExaminationService;
use App\Services\TeacherPortalService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class TeacherPortalController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected TeacherPortalService $teacherPortalService,
        protected ExaminationService $examinationService
    ) {}

    /**
     * Strictly require the authenticated user to hold the teacher role (never allow
     * students or non-teacher staff to access self-scoped teacher portal endpoints).
     */
    protected function ensureTeacher(User $user): void
    {
        if (! $user->hasRole('teacher')) {
            abort(403, 'Unauthorized. Teacher portal access is restricted to teacher accounts.');
        }
    }

    public function classes(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasAnyPermission(['classes.view', 'students.view_assigned', 'attendance.record'])) {
            abort(403, 'Unauthorized to view assigned classes.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,active,inactive'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getAssignedClasses($user, $validated),
            'Teacher assigned classes retrieved successfully'
        );
    }

    public function units(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasAnyPermission(['units.view', 'assessments.manage', 'attendance.record'])) {
            abort(403, 'Unauthorized to view assigned academic units.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getAssignedUnits($user, $validated),
            'Teacher assigned units retrieved successfully'
        );
    }

    public function students(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasPermission('students.view_assigned')) {
            abort(403, 'Unauthorized to view assigned students.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,active,suspended,deferred,graduated,withdrawn'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:5', 'max:50'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getAssignedStudents($user, $validated),
            'Teacher assigned students retrieved successfully'
        );
    }

    public function showStudent(Request $request, StudentProfile $student): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasPermission('students.view_assigned')) {
            abort(403, 'Unauthorized to view student details.');
        }

        $detail = $this->teacherPortalService->getAuthorizedStudentDetail($user, $student);
        if ($detail === null) {
            abort(403, 'Unauthorized. This student is not enrolled in any of your assigned classes.');
        }

        return $this->successResponse(
            $detail,
            'Student academic profile retrieved successfully'
        );
    }

    public function responsibilities(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasAnyPermission(['classes.view', 'units.view', 'timetable.view'])) {
            abort(403, 'Unauthorized to view teaching responsibilities.');
        }

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getTeachingResponsibilities($user, $validated),
            'Teaching responsibilities retrieved successfully'
        );
    }

    public function academicRecords(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasAnyPermission(['assessments.manage', 'examinations.enter_marks', 'students.view_assigned'])) {
            abort(403, 'Unauthorized to view academic records.');
        }

        $validated = $request->validate([
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getAcademicRecords($user, $validated),
            'Teacher academic records retrieved successfully'
        );
    }

    public function examinations(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);

        if (! $user->hasAnyPermission(['assessments.manage', 'examinations.enter_marks', 'exams.view', 'timetable.view'])) {
            abort(403, 'Unauthorized to view assigned examination schedules.');
        }

        $validated = $request->validate([
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:40'],
        ]);

        return $this->successResponse(
            $this->teacherPortalService->getExaminations($user, $validated),
            'Teacher examination schedule retrieved successfully'
        );
    }

    public function examinationCandidates(Request $request, ExamPaper $examPaper): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);
        Gate::authorize('viewCandidates', $examPaper);

        $roster = $this->examinationService->getCandidateRoster($examPaper, $user);
        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return $this->successResponse([
            'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
            'candidates' => $roster['candidates'],
            'marks_summary' => $roster['marks_summary'],
            'capabilities' => $roster['capabilities'],
        ], 'Examination candidate list retrieved successfully');
    }

    public function saveExaminationMarks(Request $request, ExamPaper $examPaper): JsonResponse
    {
        $user = $request->user();
        $this->ensureTeacher($user);
        Gate::authorize('score', $examPaper);

        $validated = $request->validate([
            'mode' => ['nullable', 'string', 'in:draft,submitted'],
            'marks' => ['required', 'array'],
            'marks.*.student_profile_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'marks.*.score' => ['nullable', 'numeric'],
            'marks.*.is_absent' => ['nullable', 'boolean'],
            'marks.*.irregularity_reported' => ['nullable', 'boolean'],
            'marks.*.remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $mode = $validated['mode'] ?? 'draft';

        $roster = $this->examinationService->saveMarks(
            $examPaper,
            $validated['marks'],
            (int) $user->id,
            $mode,
            false,
            null,
            true
        );

        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return $this->successResponse([
            'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
            'candidates' => $roster['candidates'],
            'marks_summary' => $roster['marks_summary'],
            'capabilities' => $roster['capabilities'],
        ], $mode === 'submitted'
            ? 'Examination marks finalized and submitted successfully.'
            : 'Draft marks saved successfully.');
    }
}
