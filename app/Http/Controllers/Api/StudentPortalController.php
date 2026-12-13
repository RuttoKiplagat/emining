<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\MpesaService;
use App\Services\Providers\MpesaDarajaProvider;
use App\Services\StudentPortalService;
use App\Support\Money;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StudentPortalController extends Controller
{
    use ApiResponse;

    public function __construct(protected StudentPortalService $studentPortalService) {}

    /**
     * Strictly require the authenticated user to hold the student role (never allow admin/staff
     * impersonation or non-student access on self-scoped student portal endpoints).
     */
    protected function ensureStudent(User $user): void
    {
        if (! $user->hasRole('student')) {
            abort(403, 'Unauthorized. Student portal access is restricted to student accounts.');
        }
    }

    public function program(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasAnyPermission(['students.view_own', 'programs.view'])) {
            abort(403, 'Unauthorized to view student program details.');
        }

        return $this->successResponse(
            $this->studentPortalService->getProgramProfile($user),
            'Student program details retrieved successfully'
        );
    }

    public function units(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasAnyPermission(['students.view_own', 'units.view', 'registrations.register_own'])) {
            abort(403, 'Unauthorized to view student academic units.');
        }

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,draft,submitted,approved,rejected'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getAcademicUnits($user, $validated),
            'Student academic units retrieved successfully'
        );
    }

    public function academicRecords(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasAnyPermission(['results.view_own', 'assessments.view_own'])) {
            abort(403, 'Unauthorized to view student academic records.');
        }

        $validated = $request->validate([
            'semester_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getAcademicRecords($user, $validated),
            'Student academic records retrieved successfully'
        );
    }

    public function fees(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student financial records.');
        }

        return $this->successResponse(
            $this->studentPortalService->getFeesOverview($user),
            'Student financial summary retrieved successfully'
        );
    }

    public function invoices(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student invoices.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:all,issued,partially_paid,paid,overdue,cancelled'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getMyInvoices($user, $validated),
            'Student invoices retrieved successfully'
        );
    }

    public function showInvoice(Request $request, int $invoiceId): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to view student invoice.');
        }

        $invoice = Invoice::find($invoiceId);
        if (! $invoice || (int) $invoice->student_profile_id !== (int) $user->studentProfile->id || $invoice->status === 'draft') {
            abort(403, 'Unauthorized access to requested invoice.');
        }

        $this->authorize('view', $invoice);

        return $this->successResponse(
            $this->studentPortalService->getMyInvoiceDetail($user, $invoice),
            'Student invoice details retrieved successfully'
        );
    }

    public function payments(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student payments.');
        }

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getMyPayments($user, $validated),
            'Student payment history retrieved successfully'
        );
    }

    public function showPayment(Request $request, int $paymentId): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to view student payment details.');
        }

        $payment = Payment::find($paymentId);
        if (! $payment || (int) $payment->student_profile_id !== (int) $user->studentProfile->id || $payment->status !== 'completed') {
            abort(403, 'Unauthorized access to requested payment.');
        }

        $this->authorize('view', $payment);

        return $this->successResponse(
            $this->studentPortalService->getMyPaymentReceipt($user, $payment),
            'Student payment receipt retrieved successfully'
        );
    }

    public function paymentReceipt(Request $request, int $paymentId): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to view student receipt.');
        }

        $payment = Payment::find($paymentId);
        if (! $payment || (int) $payment->student_profile_id !== (int) $user->studentProfile->id || $payment->status !== 'completed') {
            abort(403, 'Unauthorized access to requested receipt.');
        }

        $this->authorize('issueReceipt', $payment);

        return $this->successResponse(
            $this->studentPortalService->getMyPaymentReceipt($user, $payment),
            'Student payment receipt retrieved successfully'
        );
    }

    public function ledger(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student financial ledger.');
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'entry_type' => ['nullable', 'string', 'in:all,charge,invoice_charge,payment'],
            'search' => ['nullable', 'string', 'max:120'],
            'sort_direction' => ['nullable', 'string', 'in:asc,desc'],
            'per_page' => ['nullable'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getMyLedger($user, $validated),
            'Student financial ledger retrieved successfully'
        );
    }

    public function statement(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student financial statement.');
        }

        $validated = $request->validate([
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getMyStatement($user, $validated),
            'Student financial statement retrieved successfully'
        );
    }

    public function mpesaTransactions(Request $request, MpesaService $mpesaService, MpesaDarajaProvider $provider): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own')) {
            abort(403, 'Unauthorized to view student M-Pesa payment requests.');
        }

        $student = $user->studentProfile;
        if (! $student) {
            return $this->successResponse([
                'has_profile' => false,
                'provider' => $provider->safeStatus(),
                'transactions' => [],
            ]);
        }

        $paginator = $mpesaService->listTransactions($request->only(['status', 'per_page', 'page']), $student->id);
        $items = $paginator->getCollection()->map(fn (MpesaTransaction $tx) => [
            'id' => $tx->id,
            'transaction_mode' => $tx->transaction_mode,
            'checkout_request_id' => $tx->checkout_request_id,
            'mpesa_receipt_number' => $tx->mpesa_receipt_number,
            'phone_number' => $tx->phone_number,
            'account_reference' => $tx->account_reference,
            'amount' => Money::toFloat($tx->amount),
            'currency' => $tx->currency,
            'status' => $tx->status,
            'result_desc' => $tx->result_desc,
            'invoice_number' => $tx->invoice?->invoice_number,
            'payment_id' => $tx->payment_id,
            'receipt_number' => $tx->payment?->receipt_number,
            'created_at' => $tx->created_at?->toIso8601String(),
        ])->values()->all();

        return $this->successResponse([
            'has_profile' => true,
            'provider' => $provider->safeStatus(),
            'transactions' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ], 'Student M-Pesa payment requests retrieved successfully');
    }

    public function initiateMpesaStk(Request $request, MpesaService $mpesaService): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to initiate M-Pesa fee payments.');
        }

        $validated = $request->validate([
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'phone_number' => ['required', 'string', 'max:30'],
            'amount' => ['required', 'numeric', 'min:1'],
            'description' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        // Strictly scope to authenticated student profile, never allowing cross-student initiation
        $tx = $mpesaService->initiateStkPush($validated, $user, forcedStudent: $user->studentProfile);

        return $this->successResponse([
            'id' => $tx->id,
            'checkout_request_id' => $tx->checkout_request_id,
            'account_reference' => $tx->account_reference,
            'amount' => Money::toFloat($tx->amount),
            'currency' => $tx->currency,
            'status' => $tx->status,
            'result_desc' => $tx->result_desc,
            'created_at' => $tx->created_at?->toIso8601String(),
        ], 'M-Pesa payment prompt sent to your phone. Enter your M-Pesa PIN to complete.', 201);
    }

    public function mpesaTransactionStatus(Request $request, int $transactionId): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to view M-Pesa payment status.');
        }

        $tx = MpesaTransaction::with(['invoice:id,invoice_number', 'payment:id,receipt_number'])
            ->whereKey($transactionId)
            ->where('student_profile_id', $user->studentProfile->id)
            ->first();

        if (! $tx) {
            abort(403, 'Unauthorized access to M-Pesa transaction status.');
        }

        return $this->successResponse([
            'id' => $tx->id,
            'checkout_request_id' => $tx->checkout_request_id,
            'mpesa_receipt_number' => $tx->mpesa_receipt_number,
            'account_reference' => $tx->account_reference,
            'amount' => Money::toFloat($tx->amount),
            'currency' => $tx->currency,
            'status' => $tx->status,
            'result_desc' => $tx->result_desc,
            'payment_id' => $tx->payment_id,
            'receipt_number' => $tx->payment?->receipt_number,
        ]);
    }

    public function queryMpesaStatus(Request $request, int $transactionId, MpesaService $mpesaService): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('finance.view_own') || ! $user->studentProfile) {
            abort(403, 'Unauthorized to verify M-Pesa payment status.');
        }

        $tx = MpesaTransaction::whereKey($transactionId)
            ->where('student_profile_id', $user->studentProfile->id)
            ->first();

        if (! $tx) {
            abort(403, 'Unauthorized access to M-Pesa transaction.');
        }

        $res = $mpesaService->verifyStkStatus($tx, $user);
        /** @var MpesaTransaction $updated */
        $updated = $res['transaction'] ?? $tx->fresh(['payment']);

        return $this->successResponse([
            'id' => $updated->id,
            'outcome' => $res['outcome'] ?? $updated->status,
            'status' => $updated->status,
            'mpesa_receipt_number' => $updated->mpesa_receipt_number,
            'result_desc' => $updated->result_desc,
            'payment_id' => $updated->payment_id,
            'receipt_number' => $updated->payment?->receipt_number,
        ]);
    }

    public function attendance(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasPermission('attendance.view_own')) {
            abort(403, 'Unauthorized to view student attendance records.');
        }

        $validated = $request->validate([
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,present,late,absent,excused'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getAttendanceOverview($user, $validated),
            'Student attendance records retrieved successfully'
        );
    }

    public function examinations(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->ensureStudent($user);

        if (! $user->hasAnyPermission(['results.view_own', 'assessments.view_own', 'timetable.view'])) {
            abort(403, 'Unauthorized to view student examination schedules.');
        }

        $validated = $request->validate([
            'semester_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return $this->successResponse(
            $this->studentPortalService->getExaminations($user, $validated),
            'Student examination schedule retrieved successfully'
        );
    }
}
