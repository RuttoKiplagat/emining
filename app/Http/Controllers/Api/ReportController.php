<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\FinanceIntegrityAuditService;
use App\Services\FinanceReportService;
use App\Services\ReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function __construct(
        protected ReportService $service,
        private FinanceReportService $financeReportService,
        private FinanceIntegrityAuditService $integrityAuditService
    ) {}

    public function performance(Request $request, int $unitId): JsonResponse
    {
        if (! $request->user()->hasPermission('reports.view_academic')) {
            abort(403);
        }

        $filters = $request->validate([
            'academic_year_id' => 'nullable|integer|min:1',
            'semester_id' => 'nullable|integer|min:1',
        ]);

        return response()->json(['data' => $this->service->getUnitPerformance($unitId, $filters)]);
    }

    public function transcript(Request $request, int $studentId): JsonResponse
    {
        // A student can view their own transcript (with results.view_own), others need academic reporting permissions
        $user = $request->user();
        $includeSensitivePii = $user->isSuperAdmin() || $user->hasPermission('students.view_all');

        if ($user->hasRole('student')) {
            if (! $user->hasPermission('results.view_own')) {
                abort(403, 'Unauthorized access to transcript.');
            }
            $studentProfile = StudentProfile::where('user_id', $user->id)->first();
            if (! $studentProfile || (int) $studentProfile->id !== $studentId) {
                abort(403, 'Unauthorized access to transcript.');
            }
            $includeSensitivePii = true;
        } elseif (! $user->hasPermission('reports.view_academic')) {
            abort(403);
        }

        return response()->json(['data' => $this->service->getStudentTranscript($studentId, $includeSensitivePii)]);
    }

    public function exportTranscript(Request $request, int $studentId): StreamedResponse
    {
        $user = $request->user();
        $includeSensitivePii = $user->isSuperAdmin() || $user->hasPermission('students.view_all');

        if ($user->hasRole('student')) {
            if (! $user->hasPermission('results.view_own')) {
                abort(403, 'Unauthorized access to transcript export.');
            }
            $studentProfile = StudentProfile::where('user_id', $user->id)->first();
            if (! $studentProfile || (int) $studentProfile->id !== $studentId) {
                abort(403, 'Unauthorized access to transcript export.');
            }
            $includeSensitivePii = true;
        } else {
            if (! $user->isSuperAdmin() && ! $user->hasPermission('reports.view_academic')) {
                abort(403, 'Unauthorized access to academic transcript.');
            }
            if (! $user->isSuperAdmin() && ! $user->hasPermission('reports.export')) {
                abort(403, 'Unauthorized to export academic transcripts.');
            }
        }

        return $this->service->streamStudentTranscriptCsv($studentId, $includeSensitivePii);
    }

    public function ownTranscript(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('results.view_own')) {
            abort(403, 'Only authorized students can access their own transcript via this endpoint.');
        }

        $studentProfile = StudentProfile::where('user_id', $user->id)->first();
        if (! $studentProfile) {
            return response()->json([
                'data' => [
                    'has_profile' => false,
                    'institution' => $this->service->getInstitutionMetadata(),
                    'transcript_reference' => null,
                    'generated_at' => now()->toIso8601String(),
                    'student' => null,
                    'overall_summary' => null,
                    'transcript' => [],
                ],
            ]);
        }

        return response()->json(['data' => $this->service->getStudentTranscript($studentProfile->id, true)]);
    }

    public function exportOwnTranscript(Request $request): StreamedResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('results.view_own')) {
            abort(403, 'Only authorized students can export their own transcript via this endpoint.');
        }

        $studentProfile = StudentProfile::where('user_id', $user->id)->first();
        if (! $studentProfile) {
            abort(404, 'Student profile not linked yet.');
        }

        return $this->service->streamStudentTranscriptCsv($studentProfile->id, true);
    }

    public function attendanceDeficit(Request $request): JsonResponse
    {
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('reports.view_academic')) {
            abort(403);
        }

        $validated = $request->validate([
            'threshold' => 'nullable|numeric|between:0,100',
            'scope' => 'nullable|string|in:overall,per_unit',
            'academic_year_id' => 'nullable|integer|min:1',
            'semester_id' => 'nullable|integer|min:1',
            'program_id' => 'nullable|integer|min:1',
            'class_group_id' => 'nullable|integer|min:1',
            'unit_id' => 'nullable|integer|min:1',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'search' => 'nullable|string|max:120',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);
        $threshold = isset($validated['threshold']) ? (float) $validated['threshold'] : null;
        $resolvedThreshold = $threshold ?? AttendanceService::getMinAttendanceThreshold();
        $scope = (string) ($validated['scope'] ?? 'overall');
        $filters = array_intersect_key($validated, array_flip(['scope', 'academic_year_id', 'semester_id', 'program_id', 'class_group_id', 'unit_id', 'date_from', 'date_to', 'search', 'per_page']));

        $paginator = $this->service->getAttendanceDeficits($threshold, $filters);

        return response()->json(array_merge($paginator->toArray(), [
            'meta' => [
                'threshold' => $resolvedThreshold,
                'scope' => $scope,
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]));
    }

    public function exportAttendanceDeficit(Request $request): StreamedResponse
    {
        if (! $request->user()->isSuperAdmin() && (! $request->user()->hasPermission('reports.view_academic') || ! $request->user()->hasPermission('reports.export'))) {
            abort(403, 'Unauthorized to export attendance deficit report.');
        }

        $validated = $request->validate([
            'threshold' => 'nullable|numeric|between:0,100',
            'scope' => 'nullable|string|in:overall,per_unit',
            'academic_year_id' => 'nullable|integer|min:1',
            'semester_id' => 'nullable|integer|min:1',
            'program_id' => 'nullable|integer|min:1',
            'class_group_id' => 'nullable|integer|min:1',
            'unit_id' => 'nullable|integer|min:1',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date',
            'search' => 'nullable|string|max:120',
        ]);
        $threshold = isset($validated['threshold']) ? (float) $validated['threshold'] : null;
        $filters = array_intersect_key($validated, array_flip(['scope', 'academic_year_id', 'semester_id', 'program_id', 'class_group_id', 'unit_id', 'date_from', 'date_to', 'search']));

        return $this->service->streamAttendanceDeficitCsv($threshold, $filters);
    }

    public function financeLookups(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        return response()->json(['data' => $this->financeReportService->getLookups()]);
    }

    public function feeCollection(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'provider' => ['nullable', 'string', 'max:40'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return response()->json(['data' => $this->financeReportService->getFeeCollectionReport($filters)]);
    }

    public function feeDefaulters(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        $filters = $request->validate([
            'program_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'account_status' => ['nullable', 'string', 'in:all,active,hold,closed'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getOutstandingBalancesReport($filters, legacyDefaultersFormat: true));
    }

    public function outstandingBalances(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());
        $this->normalizeBooleanQueryParams($request, ['include_archived']);

        $filters = $request->validate([
            'program_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'account_status' => ['nullable', 'string', 'in:all,active,hold,closed'],
            'balance_state' => ['nullable', 'string', 'in:all,owing,credit,cleared'],
            'min_balance' => ['nullable', 'numeric', 'min:0'],
            'include_archived' => ['sometimes', 'boolean'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getOutstandingBalancesReport($filters));
    }

    public function financeInvoices(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());
        $this->normalizeBooleanQueryParams($request, ['overdue_only']);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:30'],
            'overdue_only' => ['sometimes', 'boolean'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getInvoiceReport($filters));
    }

    public function financePayments(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'provider' => ['nullable', 'string', 'max:40'],
            'verification_status' => ['nullable', 'string', 'max:40'],
            'reconciliation_status' => ['nullable', 'string', 'in:all,reconciled,unreconciled'],
            'allocation_status' => ['nullable', 'string', 'in:all,unallocated,partial,allocated'],
            'status' => ['nullable', 'string', 'max:30'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getPaymentReport($filters));
    }

    public function financeAllocations(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'allocation_state' => ['nullable', 'string', 'in:all,allocated,partial'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getAllocationReport($filters));
    }

    public function financeReconciliation(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        $filters = $request->validate([
            'source' => ['nullable', 'string', 'in:all,mpesa,bank'],
            'status' => ['nullable', 'string', 'max:40'],
            'reconciliation_status' => ['nullable', 'string', 'max:40'],
            'bank_import_id' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:120'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json($this->financeReportService->getReconciliationReport($filters));
    }

    public function studentStatement(Request $request, int $studentId): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());
        $this->normalizeBooleanQueryParams($request, ['include_cancelled']);

        $filters = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'include_cancelled' => ['sometimes', 'boolean'],
        ]);

        return response()->json(['data' => $this->financeReportService->getStudentStatementReport($studentId, $filters)]);
    }

    public function financeIntegrityAudit(Request $request): JsonResponse
    {
        $this->authorizeFinanceReport($request->user());

        return response()->json(['data' => $this->integrityAuditService->runAudit()]);
    }

    public function exportFinanceReport(Request $request, string $reportType): StreamedResponse
    {
        $user = $request->user();
        $this->authorizeFinanceReport($user);

        if (! $user->isSuperAdmin() && ! $user->hasPermission('reports.export')) {
            abort(403, 'Unauthorized to export financial reports.');
        }

        $this->normalizeBooleanQueryParams($request, ['include_archived', 'include_cancelled', 'overdue_only']);

        $filters = $request->validate([
            'format' => ['nullable', 'string', 'in:csv'],
            'search' => ['nullable', 'string', 'max:120'],
            'student_profile_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'account_status' => ['nullable', 'string', 'in:all,active,hold,closed'],
            'balance_state' => ['nullable', 'string', 'in:all,owing,credit,cleared'],
            'include_archived' => ['sometimes', 'boolean'],
            'include_cancelled' => ['sometimes', 'boolean'],
            'status' => ['nullable', 'string', 'max:40'],
            'reconciliation_status' => ['nullable', 'string', 'max:40'],
            'allocation_status' => ['nullable', 'string', 'max:40'],
            'allocation_state' => ['nullable', 'string', 'max:40'],
            'verification_status' => ['nullable', 'string', 'max:40'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'provider' => ['nullable', 'string', 'max:40'],
            'source' => ['nullable', 'string', 'in:all,mpesa,bank'],
            'bank_import_id' => ['nullable', 'integer', 'min:1'],
            'overdue_only' => ['sometimes', 'boolean'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return $this->financeReportService->streamCsvExport($reportType, $filters, $user);
    }

    public function enrollmentStats(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('reports.view_admissions')) {
            abort(403);
        }

        $filters = $request->validate([
            'academic_year_id' => 'nullable|integer|min:1',
            'program_id' => 'nullable|integer|min:1',
            'intake_id' => 'nullable|integer|min:1',
        ]);

        return response()->json(['data' => $this->service->getEnrollmentStats($filters)]);
    }

    public function admissionsFunnel(Request $request): JsonResponse
    {
        if (! $request->user()->hasPermission('reports.view_admissions')) {
            abort(403);
        }

        $filters = $request->validate([
            'intake_id' => 'nullable|integer|min:1',
            'program_id' => 'nullable|integer|min:1',
            'academic_year_id' => 'nullable|integer|min:1',
        ]);

        return response()->json(['data' => $this->service->getAdmissionsFunnel($filters)]);
    }

    private function authorizeFinanceReport(?User $user): void
    {
        if (! $user || (! $user->isSuperAdmin() && ! $user->hasAnyPermission(['reports.view_finance', 'finance.view_reports']))) {
            abort(403, 'Unauthorized to access finance reports.');
        }
    }
}
