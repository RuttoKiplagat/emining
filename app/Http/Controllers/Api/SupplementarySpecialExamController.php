<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPaper;
use App\Models\SupplementarySpecialExam;
use App\Services\SupplementaryExamService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class SupplementarySpecialExamController extends Controller
{
    public function __construct(protected SupplementaryExamService $service) {}

    public function lookups(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SupplementarySpecialExam::class);

        return response()->json([
            'success' => true,
            'data' => $this->service->getLookups($request->user()),
        ]);
    }

    public function eligibility(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SupplementarySpecialExam::class);

        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'category' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->getEligibilityList($filters),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', SupplementarySpecialExam::class);

        $filters = $request->validate([
            'exam_type' => ['nullable', 'string', 'max:30'],
            'approval_status' => ['nullable', 'string', 'max:30'],
            'revision_status' => ['nullable', 'string', 'max:30'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'exam_period_id' => ['nullable', 'integer', 'min:1'],
            'exam_paper_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->listAttempts($filters, $request->user(), studentSelfOnly: false),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        Gate::authorize('registerSupplementary', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'exam_type' => ['required', 'string', 'in:supplementary,retake'],
            'student_unit_result_id' => ['nullable', 'integer', 'exists:student_unit_results,id'],
            'student_unit_result_ids' => ['nullable', 'array'],
            'student_unit_result_ids.*' => ['integer', 'exists:student_unit_results,id'],
            'exam_period_id' => ['nullable', 'integer', 'exists:exam_periods,id'],
            'exam_paper_id' => ['nullable', 'integer', 'exists:exam_papers,id'],
            'auto_approve' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $outcome = $this->service->registerSupplementaryOrRetake($validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => sprintf('Registered %d %s examination attempt(s) successfully.', $outcome['registered_count'], $validated['exam_type']),
            'data' => $outcome,
        ], 201);
    }

    public function storeSpecialStaff(Request $request): JsonResponse
    {
        Gate::authorize('registerSupplementary', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'student_unit_result_id' => ['required', 'integer', 'exists:student_unit_results,id'],
            'exam_period_id' => ['nullable', 'integer', 'exists:exam_periods,id'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $record = $this->service->requestSpecialExam($validated, $request->user(), isStudentInitiator: false);

        return response()->json([
            'success' => true,
            'message' => 'Special examination request recorded for review.',
            'data' => $record,
        ], 201);
    }

    public function decide(Request $request, SupplementarySpecialExam $attempt): JsonResponse
    {
        Gate::authorize('decide', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'exam_period_id' => ['nullable', 'integer', 'exists:exam_periods,id'],
            'exam_paper_id' => ['nullable', 'integer', 'exists:exam_papers,id'],
            'notes' => ['nullable', 'string', 'max:500'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->service->decideAttempt($attempt, $validated['decision'], $request->user(), $validated);

        return response()->json([
            'success' => true,
            'message' => sprintf('Examination request %s successfully.', $validated['decision']),
            'data' => $updated,
        ]);
    }

    public function schedule(Request $request): JsonResponse
    {
        Gate::authorize('schedule', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'attempt_id' => ['nullable', 'integer', 'exists:supplementary_special_exams,id'],
            'attempt_ids' => ['nullable', 'array'],
            'attempt_ids.*' => ['integer', 'exists:supplementary_special_exams,id'],
            'exam_paper_id' => ['nullable', 'integer', 'exists:exam_papers,id'],
            'exam_period_id' => ['nullable', 'integer', 'exists:exam_periods,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'title' => ['nullable', 'string', 'max:200'],
            'exam_date' => ['nullable', 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:600'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'venue' => ['nullable', 'string', 'max:150'],
            'invigilator_id' => ['nullable', 'integer', 'exists:teacher_profiles,id'],
            'max_score' => ['nullable', 'numeric', 'gt:0', 'max:1000'],
            'weight' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:3000'],
            'status' => ['nullable', 'string', 'in:draft,scheduled,approved'],
        ]);

        $outcome = $this->service->scheduleOrLinkPaper($validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => sprintf('Scheduled and linked %d candidate attempt(s) to examination paper.', $outcome['linked_count']),
            'data' => $outcome,
        ]);
    }

    public function attachInvoice(Request $request, SupplementarySpecialExam $attempt): JsonResponse
    {
        $user = $request->user();
        if (! $user->isSuperAdmin() && ! $user->hasAnyPermission(['finance.manage_invoices', 'finance.manage_accounts'])) {
            abort(403, 'Only authorized finance or administrative staff can generate or link examination fee invoices.');
        }

        // Explicitly ignore any client-supplied payment flags; payment status comes strictly from trusted Invoice records.
        $validated = $request->validate([
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'fee_structure_id' => ['nullable', 'integer', 'exists:fee_structures,id'],
        ]);

        $updated = $this->service->attachOrGenerateFeeInvoice($attempt, $validated, $user);

        return response()->json([
            'success' => true,
            'message' => 'Examination fee invoice linked successfully.',
            'data' => $updated,
        ]);
    }

    public function calculateRevision(Request $request, SupplementarySpecialExam $attempt): JsonResponse
    {
        Gate::authorize('calculateRevision', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'grading_scheme_id' => ['nullable', 'integer', 'exists:grading_schemes,id'],
        ]);

        $updated = $this->service->calculateStagedRevision(
            $attempt,
            $request->user(),
            ! empty($validated['grading_scheme_id']) ? (int) $validated['grading_scheme_id'] : null
        );

        return response()->json([
            'success' => true,
            'message' => 'Staged draft result revision calculated from locked marks.',
            'data' => $updated,
        ]);
    }

    public function calculatePaperRevisions(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('calculateRevision', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'grading_scheme_id' => ['nullable', 'integer', 'exists:grading_schemes,id'],
        ]);

        $outcome = $this->service->calculatePaperRevisions(
            $examPaper,
            $request->user(),
            ! empty($validated['grading_scheme_id']) ? (int) $validated['grading_scheme_id'] : null
        );

        return response()->json([
            'success' => true,
            'message' => sprintf('Calculated %d staged result revision(s) cleanly.', $outcome['calculated_count']),
            'data' => $outcome,
        ]);
    }

    public function approveRevision(Request $request, SupplementarySpecialExam $attempt): JsonResponse
    {
        Gate::authorize('approveRevision', SupplementarySpecialExam::class);

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->service->approveStagedRevision($attempt, $request->user(), $validated['notes'] ?? null);

        return response()->json([
            'success' => true,
            'message' => 'Staged result revision approved for publication.',
            'data' => $updated,
        ]);
    }

    public function publishRevision(Request $request, SupplementarySpecialExam $attempt): JsonResponse
    {
        Gate::authorize('publishRevision', SupplementarySpecialExam::class);

        $updated = $this->service->publishStagedRevision($attempt, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Result revision officially published and prior attempt archived.',
            'data' => $updated,
        ]);
    }

    public function studentIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('results.view_own')) {
            abort(403, 'Only authorized students can access their special and supplementary examination records.');
        }

        $filters = $request->validate([
            'exam_type' => ['nullable', 'string', 'max:30'],
            'approval_status' => ['nullable', 'string', 'max:30'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->listAttempts($filters, $user, studentSelfOnly: true),
        ]);
    }

    public function studentRequestSpecial(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('results.view_own')) {
            abort(403, 'Only authorized students can submit self-service Special Examination requests.');
        }

        $validated = $request->validate([
            'student_unit_result_id' => ['required', 'integer', 'exists:student_unit_results,id'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $record = $this->service->requestSpecialExam($validated, $user, isStudentInitiator: true);

        return response()->json([
            'success' => true,
            'message' => 'Your Special Examination request has been submitted for academic review.',
            'data' => $record,
        ], 201);
    }
}
