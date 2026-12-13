<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentMethod;
use App\Enums\PaymentVerificationStatus;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReconciliationService
{
    public function __construct(
        private PaymentAllocationService $paymentService,
        private AuditService $auditService
    ) {}

    /**
     * Authoritative unified reconciliation overview across M-Pesa, Bank CSV statements, and Payments.
     *
     * @return array<string, mixed>
     */
    public function getSummary(): array
    {
        $mpesaPending = MpesaTransaction::whereIn('status', ['initiated', 'pending_verification'])->count();
        $mpesaAttention = MpesaTransaction::whereIn('reconciliation_status', ['unmatched', 'duplicate', 'amount_mismatch', 'reference_mismatch', 'conflict'])->count();
        $mpesaFailed = MpesaTransaction::whereIn('status', ['failed', 'cancelled', 'timeout'])->count();
        $mpesaVerified = MpesaTransaction::where('status', 'completed')->count();

        $bankMatchedExisting = BankStatementLine::where('reconciliation_status', 'matched_existing')->count();
        $bankSuggested = BankStatementLine::where('reconciliation_status', 'suggested')->count();
        $bankUnmatched = BankStatementLine::whereIn('reconciliation_status', ['unmatched', 'ambiguous', 'amount_mismatch', 'reference_mismatch'])->count();
        $bankDuplicate = BankStatementLine::where('reconciliation_status', 'duplicate')->count();
        $bankReconciled = BankStatementLine::where('reconciliation_status', 'reconciled')->count();

        $unreconciledManual = Payment::where('status', 'completed')
            ->where('verification_status', PaymentVerificationStatus::MANUAL_ENTRY->value)
            ->count();

        return [
            'mpesa' => [
                'pending_verification' => $mpesaPending,
                'needs_reconciliation' => $mpesaAttention,
                'failed_or_cancelled' => $mpesaFailed,
                'verified_completed' => $mpesaVerified,
            ],
            'bank' => [
                'imports_count' => BankStatementImport::count(),
                'matched_existing' => $bankMatchedExisting,
                'suggested' => $bankSuggested,
                'unmatched_or_mismatch' => $bankUnmatched,
                'duplicates' => $bankDuplicate,
                'reconciled' => $bankReconciled,
            ],
            'payments' => [
                'manual_unreconciled_count' => $unreconciledManual,
                'gateway_verified_count' => Payment::where('status', 'completed')->where('verification_status', PaymentVerificationStatus::GATEWAY_VERIFIED->value)->count(),
                'bank_reconciled_count' => Payment::where('status', 'completed')->where('verification_status', PaymentVerificationStatus::BANK_RECONCILED->value)->count(),
            ],
            'action_required_total' => $mpesaPending + $mpesaAttention + $bankMatchedExisting + $bankSuggested + $bankUnmatched + $bankDuplicate,
        ];
    }

    /**
     * Unified paginated or filtered reconciliation queue across M-Pesa & Bank statement lines.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getQueue(array $filters = []): array
    {
        $source = strtolower(trim((string) ($filters['source'] ?? 'all')));
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? 'all')));
        $search = strtolower(trim((string) ($filters['search'] ?? '')));

        $bankLines = collect();
        $mpesaTxs = collect();

        if ($source === 'all' || $source === 'bank') {
            $bQuery = BankStatementLine::query()
                ->with([
                    'statementImport:id,bank_name,account_number,file_name,imported_at',
                    'matchedStudent:id,admission_number,first_name,last_name,deleted_at',
                    'matchedInvoice:id,invoice_number,description,amount,amount_paid,balance,status',
                    'matchedPayment:id,receipt_number,external_reference,amount,status,verification_status',
                    'reconciler:id,name',
                ])
                ->orderByDesc('id');

            if ($statusFilter !== 'all') {
                if ($statusFilter === 'action_required') {
                    $bQuery->whereNotIn('reconciliation_status', ['reconciled', 'ignored']);
                } else {
                    $bQuery->where('reconciliation_status', $statusFilter);
                }
            }
            if ($search !== '') {
                $bQuery->where(function ($q) use ($search) {
                    $q->where('bank_reference', 'like', "%{$search}%")
                        ->orWhere('narration', 'like', "%{$search}%")
                        ->orWhere('extracted_reference', 'like', "%{$search}%")
                        ->orWhere('payer_name', 'like', "%{$search}%");
                });
            }

            $bankLines = $bQuery->limit(150)->get()->map(fn (BankStatementLine $l) => [
                'uid' => 'bank-'.$l->id,
                'source' => 'bank',
                'record_id' => $l->id,
                'import_id' => $l->bank_statement_import_id,
                'bank_name' => $l->statementImport?->bank_name,
                'file_name' => $l->statementImport?->file_name,
                'date' => $l->transaction_date?->format('Y-m-d'),
                'reference' => $l->bank_reference ?: $l->extracted_reference,
                'description' => $l->narration,
                'payer' => $l->payer_name,
                'amount' => Money::toFloat($l->credit_amount),
                'debit_amount' => Money::toFloat($l->debit_amount),
                'currency' => $l->currency,
                'status' => $l->reconciliation_status,
                'reconciliation_status' => $l->reconciliation_status,
                'reason' => $l->mismatch_reason,
                'resolution_notes' => $l->resolution_notes,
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
                'reconciled_by' => $l->reconciler?->name,
                'reconciled_at' => $l->reconciled_at?->toIso8601String(),
                'can_reconcile' => ! in_array($l->reconciliation_status, ['reconciled', 'ignored', 'duplicate'], true) && Money::isPositive($l->credit_amount),
                'can_ignore' => ! in_array($l->reconciliation_status, ['reconciled', 'ignored'], true),
            ]);
        }

        if ($source === 'all' || $source === 'mpesa') {
            $mQuery = MpesaTransaction::query()
                ->with([
                    'student:id,admission_number,first_name,last_name,deleted_at',
                    'invoice:id,invoice_number,description,amount,amount_paid,balance,status',
                    'payment:id,receipt_number,external_reference,amount,status,verification_status',
                    'reconciler:id,name',
                ])
                ->orderByDesc('id');

            if ($statusFilter !== 'all') {
                if ($statusFilter === 'action_required') {
                    $mQuery->whereNotIn('reconciliation_status', ['reconciled', 'ignored', 'failed']);
                } else {
                    $mQuery->where('reconciliation_status', $statusFilter);
                }
            }
            if ($search !== '') {
                $mQuery->where(function ($q) use ($search) {
                    $q->where('mpesa_receipt_number', 'like', "%{$search}%")
                        ->orWhere('checkout_request_id', 'like', "%{$search}%")
                        ->orWhere('account_reference', 'like', "%{$search}%")
                        ->orWhere('phone_number', 'like', "%{$search}%");
                });
            }

            $mpesaTxs = $mQuery->limit(150)->get()->map(fn (MpesaTransaction $tx) => [
                'uid' => 'mpesa-'.$tx->id,
                'source' => 'mpesa',
                'record_id' => $tx->id,
                'transaction_mode' => $tx->transaction_mode,
                'date' => ($tx->transaction_time ?: $tx->created_at)?->format('Y-m-d'),
                'reference' => $tx->mpesa_receipt_number ?: $tx->checkout_request_id,
                'account_reference' => $tx->account_reference,
                'description' => strtoupper($tx->transaction_mode).' ('.$tx->account_reference.')',
                'payer' => $tx->phone_number ?: $tx->payer_name,
                'amount' => Money::toFloat($tx->amount),
                'debit_amount' => 0.0,
                'currency' => $tx->currency,
                'status' => $tx->status,
                'reconciliation_status' => $tx->reconciliation_status,
                'reason' => $tx->result_desc,
                'resolution_notes' => $tx->resolution_notes,
                'environment' => $tx->environment,
                'verification_mode' => $tx->verification_mode,
                'matched_student' => $tx->student ? [
                    'id' => $tx->student->id,
                    'admission_number' => $tx->student->admission_number,
                    'full_name' => trim($tx->student->first_name.' '.$tx->student->last_name),
                ] : null,
                'matched_invoice' => $tx->invoice ? [
                    'id' => $tx->invoice->id,
                    'invoice_number' => $tx->invoice->invoice_number,
                    'balance' => Money::toFloat($tx->invoice->balance ?? '0.00'),
                ] : null,
                'matched_payment' => $tx->payment ? [
                    'id' => $tx->payment->id,
                    'receipt_number' => $tx->payment->receipt_number,
                    'amount' => Money::toFloat($tx->payment->amount),
                    'verification_status' => $tx->payment->verification_status,
                ] : null,
                'reconciled_by' => $tx->reconciler?->name,
                'reconciled_at' => $tx->reconciled_at?->toIso8601String(),
                'can_query' => $tx->transaction_mode === 'stk_push' && $tx->payment_id === null && ! in_array($tx->status, ['completed', 'duplicate', 'amount_mismatch'], true),
                'can_reconcile' => $tx->payment_id === null && in_array($tx->reconciliation_status, ['unmatched', 'reference_mismatch'], true) && ! empty($tx->mpesa_receipt_number),
                'can_ignore' => $tx->payment_id === null && ! in_array($tx->reconciliation_status, ['reconciled', 'ignored'], true),
            ]);
        }

        $items = $bankLines->concat($mpesaTxs)->sortByDesc('date')->values()->all();

        return [
            'summary' => $this->getSummary(),
            'items' => $items,
        ];
    }

    /**
     * Reconcile a Bank CSV statement line (verify existing manual receipt, post verified payment, or ignore exception).
     *
     * @param  array<string, mixed>  $payload
     */
    public function reconcileBankLine(BankStatementLine $line, array $payload, User $actor): BankStatementLine
    {
        $action = strtolower(trim((string) ($payload['action'] ?? 'post_payment')));
        $notes = trim((string) ($payload['notes'] ?? ''));

        return DB::transaction(function () use ($line, $action, $notes, $payload, $actor) {
            $locked = BankStatementLine::whereKey($line->id)->lockForUpdate()->firstOrFail();

            if (in_array($locked->reconciliation_status, ['reconciled', 'ignored'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'This bank statement entry has already been finalized.',
                ]);
            }

            if ($action === 'ignore') {
                if ($notes === '') {
                    throw ValidationException::withMessages([
                        'notes' => 'Provide an audit reason before marking a bank statement entry ignored.',
                    ]);
                }
                $old = ['reconciliation_status' => $locked->reconciliation_status];
                $locked->update([
                    'reconciliation_status' => 'ignored',
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => now(),
                    'resolution_notes' => $notes,
                ]);
                $this->auditService->log('bank_line_ignored', $locked, $old, ['reconciliation_status' => 'ignored', 'notes' => $notes], "Ignored bank line #{$locked->id}: {$notes}");

                return $locked->fresh(['matchedStudent', 'matchedInvoice', 'matchedPayment', 'reconciler']);
            }

            if ($locked->reconciliation_status === 'duplicate') {
                throw ValidationException::withMessages([
                    'status' => 'Duplicate bank statement lines cannot be posted as payments; mark ignored with an audit note instead.',
                ]);
            }

            if (! Money::isPositive($locked->credit_amount)) {
                throw ValidationException::withMessages([
                    'credit_amount' => 'Only positive credit entries may be reconciled as payments.',
                ]);
            }

            if ($action === 'confirm_existing_payment') {
                $pmtId = (int) ($payload['payment_id'] ?? $locked->matched_payment_id ?? 0);
                $payment = Payment::whereKey($pmtId)->lockForUpdate()->first();
                if (! $payment) {
                    throw ValidationException::withMessages([
                        'payment_id' => 'Select a valid existing confirmed payment to match.',
                    ]);
                }
                if ($payment->status !== 'completed') {
                    throw ValidationException::withMessages([
                        'payment_id' => 'Only completed payments may be confirmed against a bank statement entry.',
                    ]);
                }
                if (
                    $payment->verification_status === PaymentVerificationStatus::BANK_RECONCILED->value
                    || BankStatementLine::where('matched_payment_id', $payment->id)
                        ->where('reconciliation_status', 'reconciled')
                        ->where('id', '!=', $locked->id)
                        ->lockForUpdate()
                        ->exists()
                ) {
                    throw ValidationException::withMessages([
                        'payment_id' => "Payment {$payment->receipt_number} is already reconciled against a bank statement line.",
                    ]);
                }
                if (strtoupper((string) $payment->currency) !== strtoupper((string) $locked->currency)) {
                    throw ValidationException::withMessages([
                        'currency' => "Currency mismatch: payment is {$payment->currency}, bank line is {$locked->currency}.",
                    ]);
                }
                if (Money::compare($payment->amount, $locked->credit_amount) !== 0) {
                    throw ValidationException::withMessages([
                        'amount' => "Amount mismatch: payment {$payment->receipt_number} is {$payment->currency} {$payment->amount}, bank line is {$locked->currency} {$locked->credit_amount}.",
                    ]);
                }

                $this->paymentService->markExistingPaymentReconciled(
                    $payment,
                    PaymentVerificationStatus::BANK_RECONCILED->value,
                    $actor,
                    ['bank_statement_line_id' => $locked->id, 'bank_reference' => $locked->bank_reference]
                );

                $locked->update([
                    'matched_payment_id' => $payment->id,
                    'matched_student_profile_id' => $payment->student_profile_id,
                    'reconciliation_status' => 'reconciled',
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => now(),
                    'resolution_notes' => $notes ?: "Matched and verified against receipt {$payment->receipt_number}.",
                ]);
                BankStatementImport::whereKey($locked->bank_statement_import_id)->increment('reconciled_rows');

                return $locked->fresh(['matchedStudent', 'matchedInvoice', 'matchedPayment', 'reconciler']);
            }

            if ($action === 'post_payment') {
                if ($locked->reconciliation_status === 'amount_mismatch' && empty($payload['allow_mismatch_override'])) {
                    throw ValidationException::withMessages([
                        'status' => 'Resolve or investigate amount mismatch explicitly before posting.',
                    ]);
                }

                $studentId = (int) ($payload['student_profile_id'] ?? $locked->matched_student_profile_id ?? 0);
                if ($studentId <= 0 || ! StudentProfile::whereNull('deleted_at')->whereKey($studentId)->exists()) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Select an active student account to allocate or credit this bank deposit.',
                    ]);
                }

                $bankRef = $locked->bank_reference ?: ('BNK-LINE-'.$locked->id);
                $payment = $this->paymentService->recordVerifiedProviderPayment([
                    'student_profile_id' => $studentId,
                    'invoice_id' => ! empty($payload['invoice_id']) ? (int) $payload['invoice_id'] : $locked->matched_invoice_id,
                    'allocations' => $payload['allocations'] ?? null,
                    'amount' => $locked->credit_amount,
                    'currency' => $locked->currency,
                    'payment_method' => (string) ($payload['payment_method'] ?? PaymentMethod::BANK_TRANSFER->value),
                    'provider' => 'bank_csv',
                    'external_reference' => $bankRef,
                    'reference_number' => $bankRef,
                    'idempotency_key' => 'bank-line-'.$locked->id,
                    'payer_name' => $locked->payer_name,
                    'payment_date' => $locked->transaction_date?->format('Y-m-d') ?? now()->format('Y-m-d'),
                    'verification_status' => PaymentVerificationStatus::BANK_RECONCILED->value,
                    'verified_by' => $actor->id,
                    'reconciled_by' => $actor->id,
                    'description' => $locked->narration ?: "Bank Deposit ({$bankRef})",
                    'remarks' => $notes ?: null,
                    'provider_metadata' => [
                        'bank_statement_import_id' => $locked->bank_statement_import_id,
                        'bank_statement_line_id' => $locked->id,
                        'bank_reference' => $bankRef,
                    ],
                ], $actor);

                $locked->update([
                    'matched_student_profile_id' => $studentId,
                    'matched_invoice_id' => ! empty($payload['invoice_id']) ? (int) $payload['invoice_id'] : $locked->matched_invoice_id,
                    'matched_payment_id' => $payment->id,
                    'reconciliation_status' => 'reconciled',
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => now(),
                    'resolution_notes' => $notes ?: "Reconciled to receipt {$payment->receipt_number}.",
                ]);
                BankStatementImport::whereKey($locked->bank_statement_import_id)->increment('reconciled_rows');

                $this->auditService->log(
                    'bank_line_reconciled',
                    $locked,
                    [],
                    ['payment_id' => $payment->id, 'receipt_number' => $payment->receipt_number, 'student_profile_id' => $studentId],
                    "Reconciled bank line #{$locked->id} ({$bankRef}) to student #{$studentId} as {$payment->receipt_number}"
                );

                return $locked->fresh(['matchedStudent', 'matchedInvoice', 'matchedPayment', 'reconciler']);
            }

            throw ValidationException::withMessages([
                'action' => 'Unsupported reconciliation action.',
            ]);
        });
    }

    /**
     * Reconcile an unmatched, reference-mismatched, or pending M-Pesa transaction under Finance governance.
     *
     * @param  array<string, mixed>  $payload
     */
    public function reconcileMpesaTransaction(MpesaTransaction $tx, array $payload, User $actor): MpesaTransaction
    {
        $action = strtolower(trim((string) ($payload['action'] ?? 'post_payment')));
        $notes = trim((string) ($payload['notes'] ?? ''));

        return DB::transaction(function () use ($tx, $action, $notes, $payload, $actor) {
            $locked = MpesaTransaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();

            if ($locked->payment_id !== null && $action === 'post_payment') {
                throw ValidationException::withMessages([
                    'status' => 'This M-Pesa transaction is already linked to a confirmed payment receipt.',
                ]);
            }

            if ($action === 'ignore' || $action === 'resolve_note') {
                if ($locked->payment_id !== null) {
                    throw ValidationException::withMessages([
                        'status' => 'Settled M-Pesa transactions linked to a confirmed payment cannot be marked ignored.',
                    ]);
                }
                if ($notes === '') {
                    throw ValidationException::withMessages([
                        'notes' => 'Audit notes are required to resolve or ignore a reconciliation item.',
                    ]);
                }
                $old = ['reconciliation_status' => $locked->reconciliation_status];
                $locked->update([
                    'reconciliation_status' => $action === 'ignore' ? 'ignored' : 'reconciled',
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => now(),
                    'resolution_notes' => $notes,
                ]);
                $this->auditService->log('mpesa_reconciliation_resolved', $locked, $old, ['reconciliation_status' => $locked->reconciliation_status, 'notes' => $notes], "Resolved M-Pesa tx #{$locked->id}: {$notes}");

                return $locked->fresh(['student', 'invoice', 'payment', 'reconciler']);
            }

            if ($action === 'post_payment') {
                if (in_array($locked->status, ['failed', 'cancelled', 'timeout', 'duplicate', 'initiated'], true)) {
                    throw ValidationException::withMessages([
                        'status' => "M-Pesa transactions in '{$locked->status}' state cannot be manually posted as confirmed payments without provider verification.",
                    ]);
                }

                if (empty($locked->mpesa_receipt_number)) {
                    throw ValidationException::withMessages([
                        'mpesa_receipt_number' => 'Cannot post an M-Pesa transaction without a verified M-Pesa receipt number.',
                    ]);
                }

                if ($locked->reconciliation_status === 'amount_mismatch') {
                    throw ValidationException::withMessages([
                        'amount' => 'Amount-mismatched M-Pesa transactions cannot be auto-posted; run status query verification or resolve explicitly with audit notes.',
                    ]);
                }

                if ($locked->status === 'pending_verification' && $notes === '') {
                    throw ValidationException::withMessages([
                        'notes' => 'Audit verification notes are required before manually confirming a pending provider transaction.',
                    ]);
                }

                $studentId = (int) ($payload['student_profile_id'] ?? $locked->student_profile_id ?? 0);
                if ($studentId <= 0 || ! StudentProfile::whereNull('deleted_at')->whereKey($studentId)->exists()) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Select a valid active student account before reconciling this M-Pesa receipt.',
                    ]);
                }

                $method = $locked->transaction_mode === 'c2b'
                    ? PaymentMethod::MPESA_C2B->value
                    : PaymentMethod::MPESA_STK->value;

                $payment = $this->paymentService->recordVerifiedProviderPayment([
                    'student_profile_id' => $studentId,
                    'invoice_id' => ! empty($payload['invoice_id']) ? (int) $payload['invoice_id'] : $locked->invoice_id,
                    'allocations' => $payload['allocations'] ?? null,
                    'amount' => $locked->amount,
                    'currency' => $locked->currency,
                    'payment_method' => $method,
                    'provider' => $method,
                    'external_reference' => $locked->mpesa_receipt_number,
                    'reference_number' => $locked->mpesa_receipt_number,
                    'idempotency_key' => 'mpesa-recon-'.$locked->id,
                    'payer_phone' => $locked->phone_number,
                    'payer_name' => $locked->payer_name,
                    'payment_date' => ($locked->transaction_time ?: now())->format('Y-m-d H:i:s'),
                    'verification_status' => PaymentVerificationStatus::GATEWAY_VERIFIED->value,
                    'verified_by' => $actor->id,
                    'reconciled_by' => $actor->id,
                    'description' => "Reconciled M-Pesa ({$locked->mpesa_receipt_number})",
                    'remarks' => $notes ?: null,
                    'provider_metadata' => [
                        'mpesa_transaction_id' => $locked->id,
                        'account_reference' => $locked->account_reference,
                        'reconciled_manually' => true,
                    ],
                ], $actor);

                $locked->update([
                    'student_profile_id' => $studentId,
                    'invoice_id' => ! empty($payload['invoice_id']) ? (int) $payload['invoice_id'] : $locked->invoice_id,
                    'payment_id' => $payment->id,
                    'status' => 'completed',
                    'verification_mode' => $locked->verification_mode ?: 'manual_reconcile',
                    'reconciliation_status' => 'reconciled',
                    'verified_by' => $locked->verified_by ?? $actor->id,
                    'verified_at' => $locked->verified_at ?? now(),
                    'reconciled_by' => $actor->id,
                    'reconciled_at' => now(),
                    'resolution_notes' => $notes ?: "Matched and posted to receipt {$payment->receipt_number}.",
                ]);

                $this->auditService->log(
                    'mpesa_transaction_reconciled',
                    $locked,
                    [],
                    ['payment_id' => $payment->id, 'receipt_number' => $payment->receipt_number, 'student_profile_id' => $studentId],
                    "Reconciled M-Pesa {$locked->mpesa_receipt_number} to student #{$studentId} ({$payment->receipt_number})"
                );

                return $locked->fresh(['student', 'invoice', 'payment', 'reconciler']);
            }

            throw ValidationException::withMessages([
                'action' => 'Unsupported M-Pesa reconciliation action.',
            ]);
        });
    }
}
