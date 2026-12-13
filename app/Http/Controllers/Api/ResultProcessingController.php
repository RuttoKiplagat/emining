<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\GradingScheme;
use App\Models\Program;
use App\Models\Semester;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\Unit;
use App\Services\ResultConsolidationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class ResultProcessingController extends Controller
{
    public function __construct(protected ResultConsolidationService $service) {}

    public function lookups(Request $request): JsonResponse
    {
        $user = $request->user();
        $isStaff = $user->isSuperAdmin() || $user->hasAnyPermission(['results.view_all', 'results.process', 'results.approve', 'results.publish', 'results.freeze']);
        $isTeacher = $user->hasRole('teacher') && $user->teacherProfile;

        if (! $isStaff && ! $isTeacher) {
            abort(403, 'Unauthorized to access examination grading lookups.');
        }

        $academicYears = AcademicYear::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'is_current']);

        $semesters = Semester::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'is_current']);

        $programs = Program::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'level']);

        $unitsQuery = Unit::query()->where('is_active', true)->orderBy('code');
        $classesQuery = ClassGroup::query()->where('is_active', true)->orderBy('code');

        if (! $isStaff && $isTeacher) {
            $assignments = TeacherAssignment::query()
                ->where('teacher_profile_id', $user->teacherProfile->id)
                ->where('status', 'active')
                ->get(['unit_id', 'class_group_id']);

            $unitsQuery->whereIn('id', $assignments->pluck('unit_id')->unique()->all() ?: [0]);
            $classesQuery->whereIn('id', $assignments->pluck('class_group_id')->unique()->all() ?: [0]);
        }

        $schemes = GradingScheme::query()
            ->where('is_active', true)
            ->with('program:id,code,name')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'name', 'program_id', 'is_default', 'min_exam_pass_percentage', 'rounding_decimals']);

        return response()->json([
            'success' => true,
            'data' => [
                'academic_years' => $academicYears,
                'semesters' => $semesters,
                'programs' => $programs,
                'units' => $unitsQuery->get(['id', 'code', 'name', 'credit_hours', 'department_id']),
                'classes' => $classesQuery->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id']),
                'grading_schemes' => $schemes,
            ],
        ]);
    }

    public function readiness(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('results.process')) {
            abort(403, 'Unauthorized to inspect result calculation readiness.');
        }

        $validated = $request->validate([
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'grading_scheme_id' => ['nullable', 'integer', 'exists:grading_schemes,id'],
        ]);

        $readiness = $this->service->checkUnitReadiness(
            (int) $validated['unit_id'],
            (int) $validated['semester_id'],
            ! empty($validated['class_group_id']) ? (int) $validated['class_group_id'] : null,
            ! empty($validated['program_id']) ? (int) $validated['program_id'] : null,
            ! empty($validated['grading_scheme_id']) ? (int) $validated['grading_scheme_id'] : null
        );

        return response()->json([
            'success' => true,
            'data' => $readiness,
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $isStaff = $user->isSuperAdmin() || $user->hasAnyPermission(['results.view_all', 'results.process', 'results.approve', 'results.publish', 'results.freeze']);
        $isTeacher = ($user->hasRole('teacher') || $user->teacherProfile) && $user->hasAnyPermission(['assessments.manage', 'examinations.enter_marks', 'results.view_all']);

        if (! $isStaff && ! $isTeacher) {
            abort(403, 'Unauthorized to view calculated results.');
        }

        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'result_status' => ['nullable', 'string', 'max:30'],
            'approval_status' => ['nullable', 'string', 'max:30'],
            'is_published' => ['nullable', 'string', 'max:20'],
            'processing_batch_ref' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        if (! $isStaff && $isTeacher) {
            $teacher = $user->teacherProfile;
            if (! $teacher) {
                abort(403, 'Unauthorized to view unit results.');
            }

            if (! empty($filters['unit_id'])) {
                $assignedUnitIds = TeacherAssignment::where('teacher_profile_id', $teacher->id)
                    ->where('status', 'active')
                    ->pluck('unit_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if (! in_array((int) $filters['unit_id'], $assignedUnitIds, true)) {
                    abort(403, 'Unauthorized. You are not assigned to this academic unit.');
                }
            }
        }

        $paginator = $this->service->getResultsList($user, $filters);

        return response()->json([
            'success' => true,
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ]);
    }

    public function processSemesterUnit(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('results.process')) {
            abort(403);
        }

        $validated = $request->validate([
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'student_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'grading_scheme_id' => ['nullable', 'integer', 'exists:grading_schemes,id'],
        ]);

        $scheme = $this->service->resolveGradingScheme(
            null,
            isset($validated['grading_scheme_id']) ? (int) $validated['grading_scheme_id'] : null
        );

        $overrideLock = (bool) ($request->user()?->isSuperAdmin() || $request->user()?->hasPermission('results.override_lock'));
        $actorId = (int) $request->user()->id;

        [$result, $summary] = DB::transaction(function () use ($validated, $scheme, $overrideLock, $actorId) {
            $result = $this->service->processUnitResult(
                (int) $validated['student_id'],
                (int) $validated['unit_id'],
                (int) $validated['semester_id'],
                $scheme,
                $overrideLock,
                $actorId
            );

            $summary = $this->service->calculateSemesterSummary(
                (int) $validated['student_id'],
                (int) $validated['semester_id'],
                $overrideLock
            );

            return [$result, $summary];
        });

        return response()->json([
            'success' => true,
            'message' => 'Result processed successfully',
            'data' => [
                'unit_result' => $result,
                'summary' => $summary,
            ],
        ]);
    }

    public function calculateBatch(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('results.process')) {
            abort(403, 'Unauthorized to calculate batch examination results.');
        }

        $validated = $request->validate([
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'grading_scheme_id' => ['nullable', 'integer', 'exists:grading_schemes,id'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer', 'exists:student_profiles,id'],
        ]);

        $overrideLock = (bool) ($request->user()?->isSuperAdmin() || $request->user()?->hasPermission('results.override_lock'));

        $outcome = $this->service->calculateBatchResults(
            $validated,
            (int) $request->user()->id,
            $overrideLock
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Calculated draft results for %d student(s).', $outcome['processed_count']),
            'data' => $outcome,
        ]);
    }

    public function reviewSummary(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasAnyPermission(['results.view_all', 'results.process', 'results.approve', 'results.publish', 'results.freeze'])) {
            abort(403, 'Unauthorized to view result review summary.');
        }

        $filters = $this->validateGovernanceScopeFilters($request);

        return response()->json([
            'success' => true,
            'data' => $this->service->getReviewSummary($filters),
        ]);
    }

    public function approve(Request $request): JsonResponse
    {
        Gate::authorize('approve', StudentUnitResult::class);

        $validated = $request->validate(array_merge(
            $this->governanceScopeRules(),
            ['notes' => ['nullable', 'string', 'max:500']]
        ));

        $outcome = $this->service->approveResults(
            $validated,
            (int) $request->user()->id,
            $validated['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Approved %d result record(s) for publication.', $outcome['approved_count']),
            'data' => $outcome,
        ]);
    }

    public function reject(Request $request): JsonResponse
    {
        Gate::authorize('approve', StudentUnitResult::class);

        $validated = $request->validate(array_merge(
            $this->governanceScopeRules(),
            ['reason' => ['required', 'string', 'min:5', 'max:500']]
        ));

        $outcome = $this->service->rejectResults(
            $validated,
            (int) $request->user()->id,
            (string) $validated['reason']
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Rejected %d unpublished result record(s).', $outcome['rejected_count']),
            'data' => $outcome,
        ]);
    }

    public function publish(Request $request): JsonResponse
    {
        Gate::authorize('publish', StudentUnitResult::class);

        $validated = $request->validate($this->governanceScopeRules());

        $outcome = $this->service->publishResults($validated, (int) $request->user()->id);

        return response()->json([
            'success' => true,
            'message' => sprintf('Published %d official result(s) to student records.', $outcome['published_count']),
            'data' => $outcome,
        ]);
    }

    public function withdraw(Request $request): JsonResponse
    {
        Gate::authorize('withdraw', StudentUnitResult::class);

        $validated = $request->validate(array_merge(
            $this->governanceScopeRules(),
            ['reason' => ['required', 'string', 'min:5', 'max:500']]
        ));

        $outcome = $this->service->withdrawPublishedResults(
            $validated,
            (int) $request->user()->id,
            (string) $validated['reason']
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Withdrew %d published result record(s) back to draft.', $outcome['withdrawn_count']),
            'data' => $outcome,
        ]);
    }

    public function freeze(Request $request): JsonResponse
    {
        Gate::authorize('freeze', StudentUnitResult::class);

        $validated = $request->validate(array_merge(
            $this->governanceScopeRules(),
            ['notes' => ['nullable', 'string', 'max:500']]
        ));

        $outcome = $this->service->freezeTranscripts(
            $validated,
            (int) $request->user()->id,
            $validated['notes'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Officially froze %d published semester transcript(s).', $outcome['frozen_count']),
            'data' => $outcome,
        ]);
    }

    public function unfreeze(Request $request): JsonResponse
    {
        Gate::authorize('unfreeze', StudentUnitResult::class);

        $validated = $request->validate(array_merge(
            $this->governanceScopeRules(),
            ['reason' => ['required', 'string', 'min:5', 'max:500']]
        ));

        $outcome = $this->service->unfreezeTranscripts(
            $validated,
            (int) $request->user()->id,
            (string) $validated['reason']
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Unfroze %d semester transcript(s).', $outcome['unfrozen_count']),
            'data' => $outcome,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function governanceScopeRules(): array
    {
        return [
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'unit_id' => ['nullable', 'integer', 'exists:units,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'processing_batch_ref' => ['nullable', 'string', 'max:40'],
            'approval_status' => ['nullable', 'string', 'max:30'],
            'is_published' => ['nullable', 'string', 'max:20'],
            'result_status' => ['nullable', 'string', 'max:30'],
            'search' => ['nullable', 'string', 'max:120'],
            'student_ids' => ['nullable', 'array'],
            'student_ids.*' => ['integer', 'exists:student_profiles,id'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function validateGovernanceScopeFilters(Request $request): array
    {
        return $request->validate($this->governanceScopeRules());
    }
}
