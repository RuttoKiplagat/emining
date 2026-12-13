<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\MpesaTransaction;
use App\Services\BankStatementImportService;
use App\Services\MpesaService;
use App\Services\PaymentProviderManager;
use App\Services\ReconciliationService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class FinanceIntegrationController extends Controller
{
    public function __construct(
        private PaymentProviderManager $providerManager,
        private MpesaService $mpesaService,
        private BankStatementImportService $bankImportService,
        private ReconciliationService $reconciliationService
    ) {}

    public function status(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.view_all']);

        return response()->json([
            'data' => [
                'providers' => $this->providerManager->allSafeStatuses(),
                'reconciliation' => $this->reconciliationService->getSummary(),
            ],
        ]);
    }

    public function mpesaIndex(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.view_all']);

        $validated = $request->validate([
            'student_profile_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:40'],
            'reconciliation_status' => ['nullable', 'string', 'max:40'],
            'transaction_mode' => ['nullable', 'string', 'in:all,stk_push,c2b'],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $this->mpesaService->listTransactions($validated);

        $items = $paginator->getCollection()->map(fn (MpesaTransaction $tx) => $this->formatMpesaTx($tx))->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'provider' => $this->providerManager->mpesa()->safeStatus(),
        ]);
    }

    public function initiateMpesaStk(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.record_payment']);

        $validated = $request->validate([
            'student_profile_id' => ['required', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'phone_number' => ['required', 'string', 'max:30'],
            'amount' => ['required', 'numeric', 'min:1'],
            'description' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $tx = $this->mpesaService->initiateStkPush($validated, $request->user());

        return response()->json([
            'message' => 'M-Pesa STK Push initiated cleanly. Awaiting provider callback/query verification.',
            'data' => $this->formatMpesaTx($tx),
        ], 201);
    }

    public function queryMpesaStatus(Request $request, MpesaTransaction $mpesaTransaction): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.verify_payments', 'finance.record_payment']);

        $res = $this->mpesaService->verifyStkStatus($mpesaTransaction, $request->user());

        return response()->json([
            'message' => match ($res['outcome'] ?? '') {
                'completed' => 'M-Pesa transaction verified by provider and posted as confirmed payment.',
                'already_processed' => 'M-Pesa transaction was already verified and settled.',
                'cancelled', 'failed', 'timeout' => 'Provider query reported transaction not completed.',
                'amount_mismatch', 'duplicate' => 'Provider query flagged an accounting exception for reconciliation.',
                default => 'Transaction status checked; still awaiting provider confirmation.',
            },
            'outcome' => $res['outcome'] ?? 'checked',
            'data' => $this->formatMpesaTx($res['transaction'] ?? $mpesaTransaction->fresh(['student', 'invoice', 'payment'])),
        ]);
    }

    public function bankImportsIndex(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.view_all']);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $paginator = $this->bankImportService->listImports($validated);

        return response()->json([
            'data' => $paginator->getCollection()->map(fn (BankStatementImport $imp) => $this->formatImport($imp))->values()->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'provider' => $this->providerManager->bankCsv()->safeStatus(),
        ]);
    }

    public function importBankCsv(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.import_statements', 'finance.reconcile']);

        $maxKb = max(512, (int) config('services.bank_import.max_file_kb', 5120));
        $maxBytes = $maxKb * 1024;
        $validated = $request->validate([
            'bank_name' => ['required', 'string', 'max:100'],
            'account_number' => ['nullable', 'string', 'max:60'],
            'currency' => ['nullable', 'string', 'max:10'],
            'notes' => ['nullable', 'string', 'max:500'],
            'file' => ['required_without:csv_content', 'file', 'extensions:csv,txt', 'mimetypes:text/plain,text/csv,application/csv,application/vnd.ms-excel', "max:{$maxKb}"],
            'csv_content' => ['required_without:file', 'string', "max:{$maxBytes}"],
            'file_name' => ['nullable', 'string', 'max:255'],
        ]);

        $import = $this->bankImportService->importStatement($validated, $request->user());

        return response()->json([
            'message' => "Bank statement CSV processed: {$import->total_rows} line(s) imported cleanly.",
            'data' => $this->formatImport($import, includeLines: true),
        ], 201);
    }

    public function bankImportShow(Request $request, BankStatementImport $bankImport): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.view_all']);

        $loaded = $this->bankImportService->getImportDetail($bankImport);

        return response()->json([
            'data' => $this->formatImport($loaded, includeLines: true),
        ]);
    }

    public function reconciliationQueue(Request $request): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.view_all']);

        $validated = $request->validate([
            'source' => ['nullable', 'string', 'in:all,mpesa,bank'],
            'status' => ['nullable', 'string', 'max:40'],
            'search' => ['nullable', 'string', 'max:120'],
        ]);

        $res = $this->reconciliationService->getQueue($validated);

        return response()->json([
            'data' => $res['items'],
            'summary' => $res['summary'],
        ]);
    }

    public function reconcileBankLine(Request $request, BankStatementLine $line): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.reconcile']);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['confirm_existing_payment', 'post_payment', 'ignore'])],
            'student_profile_id' => ['nullable', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'payment_id' => ['nullable', 'integer', 'exists:payments,id'],
            'payment_method' => ['nullable', 'string', Rule::in(['bank_transfer', 'bank_deposit', 'other'])],
            'notes' => ['nullable', 'string', 'max:1000'],
            'allow_mismatch_override' => ['sometimes', 'boolean'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'integer', 'exists:invoices,id'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
        ]);

        $updated = $this->reconciliationService->reconcileBankLine($line, $validated, $request->user());

        return response()->json([
            'message' => $updated->reconciliation_status === 'ignored'
                ? 'Bank statement entry marked as ignored cleanly.'
                : 'Bank statement entry reconciled cleanly.',
            'data' => [
                'id' => $updated->id,
                'reconciliation_status' => $updated->reconciliation_status,
                'resolution_notes' => $updated->resolution_notes,
                'reconciled_at' => $updated->reconciled_at?->toIso8601String(),
                'reconciled_by' => $updated->reconciler?->name,
                'matched_payment' => $updated->matchedPayment ? PaymentResource::make($updated->matchedPayment)->resolve() : null,
            ],
        ]);
    }

    public function reconcileMpesaTransaction(Request $request, MpesaTransaction $mpesaTransaction): JsonResponse
    {
        $this->authorizeFinancePermission($request->user(), ['finance.reconcile']);

        $validated = $request->validate([
            'action' => ['required', 'string', Rule::in(['post_payment', 'ignore', 'resolve_note'])],
            'student_profile_id' => ['nullable', 'integer', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'invoice_id' => ['nullable', 'integer', 'exists:invoices,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'allocations' => ['nullable', 'array'],
            'allocations.*.invoice_id' => ['required_with:allocations', 'integer', 'exists:invoices,id'],
            'allocations.*.amount' => ['required_with:allocations', 'numeric', 'gt:0'],
        ]);

        $updated = $this->reconciliationService->reconcileMpesaTransaction($mpesaTransaction, $validated, $request->user());

        return response()->json([
            'message' => 'M-Pesa transaction reconciliation action completed cleanly.',
            'data' => $this->formatMpesaTx($updated),
        ]);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function authorizeFinancePermission($user, array $permissions): void
    {
        if (! $user || (! $user->isSuperAdmin() && ! $user->hasAnyPermission($permissions))) {
            abort(403, 'Unauthorized for finance integration or reconciliation operations.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMpesaTx(MpesaTransaction $tx): array
    {
        return [
            'id' => $tx->id,
            'transaction_mode' => $tx->transaction_mode,
            'merchant_request_id' => $tx->merchant_request_id,
            'checkout_request_id' => $tx->checkout_request_id,
            'mpesa_receipt_number' => $tx->mpesa_receipt_number,
            'phone_number' => $tx->phone_number,
            'payer_name' => $tx->payer_name,
            'account_reference' => $tx->account_reference,
            'amount' => Money::toFloat($tx->amount),
            'expected_amount' => $tx->expected_amount !== null ? Money::toFloat($tx->expected_amount) : null,
            'currency' => $tx->currency,
            'environment' => $tx->environment,
            'verification_mode' => $tx->verification_mode,
            'status' => $tx->status,
            'reconciliation_status' => $tx->reconciliation_status,
            'result_code' => $tx->result_code,
            'result_desc' => $tx->result_desc,
            'resolution_notes' => $tx->resolution_notes,
            'transaction_time' => $tx->transaction_time?->toIso8601String(),
            'callback_received_at' => $tx->callback_received_at?->toIso8601String(),
            'verified_at' => $tx->verified_at?->toIso8601String(),
            'reconciled_at' => $tx->reconciled_at?->toIso8601String(),
            'created_at' => $tx->created_at?->toIso8601String(),
            'student' => $tx->student ? [
                'id' => $tx->student->id,
                'admission_number' => $tx->student->admission_number,
                'full_name' => trim($tx->student->first_name.' '.$tx->student->last_name),
            ] : null,
            'invoice' => $tx->invoice ? [
                'id' => $tx->invoice->id,
                'invoice_number' => $tx->invoice->invoice_number,
                'description' => $tx->invoice->description,
                'balance' => Money::toFloat($tx->invoice->balance ?? '0.00'),
                'status' => $tx->invoice->status,
            ] : null,
            'payment' => $tx->payment ? [
                'id' => $tx->payment->id,
                'receipt_number' => $tx->payment->receipt_number,
                'amount' => Money::toFloat($tx->payment->amount),
                'status' => $tx->payment->status,
                'verification_status' => $tx->payment->verification_status,
            ] : null,
            'initiated_by' => $tx->initiator?->name,
            'reconciled_by' => $tx->reconciler?->name,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatImport(BankStatementImport $imp, bool $includeLines = false): array
    {
        $payload = [
            'id' => $imp->id,
            'bank_name' => $imp->bank_name,
            'account_number' => $imp->account_number,
            'file_name' => $imp->file_name,
            'currency' => $imp->currency,
            'total_rows' => (int) $imp->total_rows,
            'matched_rows' => (int) $imp->matched_rows,
            'unmatched_rows' => (int) $imp->unmatched_rows,
            'duplicate_rows' => (int) $imp->duplicate_rows,
            'reconciled_rows' => (int) $imp->reconciled_rows,
            'status' => $imp->status,
            'imported_by' => $imp->importer?->name ?? 'Finance Desk',
            'imported_at' => $imp->imported_at?->toIso8601String(),
            'notes' => $imp->notes,
        ];

        if ($includeLines && $imp->relationLoaded('lines')) {
            $payload['lines'] = $imp->lines->map(fn (BankStatementLine $l) => [
                'id' => $l->id,
                'line_number' => $l->line_number,
                'transaction_date' => $l->transaction_date?->format('Y-m-d'),
                'value_date' => $l->value_date?->format('Y-m-d'),
                'bank_reference' => $l->bank_reference,
                'narration' => $l->narration,
                'payer_name' => $l->payer_name,
                'credit_amount' => Money::toFloat($l->credit_amount),
                'debit_amount' => Money::toFloat($l->debit_amount),
                'currency' => $l->currency,
                'extracted_reference' => $l->extracted_reference,
                'reconciliation_status' => $l->reconciliation_status,
                'mismatch_reason' => $l->mismatch_reason,
                'resolution_notes' => $l->resolution_notes,
                'reconciled_by' => $l->reconciler?->name,
                'reconciled_at' => $l->reconciled_at?->toIso8601String(),
                'matched_student' => $l->matchedStudent ? [
                    'id' => $l->matchedStudent->id,
                    'admission_number' => $l->matchedStudent->admission_number,
                    'full_name' => trim($l->matchedStudent->first_name.' '.$l->matchedStudent->last_name),
                ] : null,
                'matched_invoice' => $l->matchedInvoice ? [
                    'id' => $l->matchedInvoice->id,
                    'invoice_number' => $l->matchedInvoice->invoice_number,
                    'balance' => Money::toFloat($l->matchedInvoice->balance ?? '0.00'),
                ] : null,
                'matched_payment' => $l->matchedPayment ? [
                    'id' => $l->matchedPayment->id,
                    'receipt_number' => $l->matchedPayment->receipt_number,
                    'amount' => Money::toFloat($l->matchedPayment->amount),
                    'verification_status' => $l->matchedPayment->verification_status,
                ] : null,
            ])->values()->all();
        }

        return $payload;
    }
}
