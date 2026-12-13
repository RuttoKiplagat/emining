<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentVerificationStatus;
use App\Enums\StudentAccountStatus;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\User;
use App\Services\Providers\MpesaDarajaProvider;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MpesaService
{
    public function __construct(
        private MpesaDarajaProvider $provider,
        private PaymentAllocationService $paymentService,
        private StudentAccountService $accountService,
        private AuditService $auditService
    ) {}

    /**
     * Paginated list of M-Pesa STK Push & C2B transactions for Finance or Student views.
     *
     * @param  array<string, mixed>  $filters
     */
    public function listTransactions(array $filters = [], ?int $scopedStudentId = null): LengthAwarePaginator
    {
        $query = MpesaTransaction::query()
            ->with([
                'student:id,admission_number,first_name,last_name,program_id,deleted_at',
                'student.program:id,code,name',
                'invoice:id,invoice_number,description,amount,amount_paid,balance,status',
                'payment:id,receipt_number,amount,status,verification_status',
                'initiator:id,name',
                'verifier:id,name',
                'reconciler:id,name',
            ])
            ->orderByDesc('id');

        if ($scopedStudentId !== null) {
            $query->where('student_profile_id', $scopedStudentId);
        } elseif (! empty($filters['student_profile_id'])) {
            $query->where('student_profile_id', (int) $filters['student_profile_id']);
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['reconciliation_status']) && $filters['reconciliation_status'] !== 'all') {
            $query->where('reconciliation_status', (string) $filters['reconciliation_status']);
        }

        if (! empty($filters['transaction_mode']) && $filters['transaction_mode'] !== 'all') {
            $query->where('transaction_mode', (string) $filters['transaction_mode']);
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('mpesa_receipt_number', 'like', "%{$term}%")
                    ->orWhere('checkout_request_id', 'like', "%{$term}%")
                    ->orWhere('account_reference', 'like', "%{$term}%")
                    ->orWhere('phone_number', 'like', "%{$term}%");
            });
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));

        return $query->paginate($perPage);
    }

    /**
     * Initiate a Daraja M-Pesa STK Push prompt safely without marking any payment confirmed yet.
     *
     * @param  array<string, mixed>  $data
     */
    public function initiateStkPush(array $data, User $actor, ?StudentProfile $forcedStudent = null): MpesaTransaction
    {
        $student = $forcedStudent ?: StudentProfile::whereNull('deleted_at')->find((int) ($data['student_profile_id'] ?? 0));
        if (! $student || $student->trashed()) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Valid active student profile is required.',
            ]);
        }

        $account = StudentAccount::whereNull('deleted_at')
            ->where('student_profile_id', $student->id)
            ->first();
        if (! $account) {
            $account = $this->accountService->ensureAccountForStudent($student->id, $actor);
        }

        $acctStatus = $account->status instanceof StudentAccountStatus
            ? $account->status
            : StudentAccountStatus::tryFrom((string) $account->status);

        if ($acctStatus === StudentAccountStatus::CLOSED) {
            throw ValidationException::withMessages([
                'student_account_id' => 'Cannot initiate M-Pesa payments on a closed student financial account.',
            ]);
        }

        $amountStr = Money::fromDecimalString($data['amount'] ?? '0.00');
        if (! Money::isPositive($amountStr) || Money::compare($amountStr, '1.00') < 0) {
            throw ValidationException::withMessages([
                'amount' => 'Payment amount must be at least KES 1.00.',
            ]);
        }

        $currency = strtoupper(trim((string) ($account->currency ?: config('services.mpesa.default_currency', 'KES'))));
        if ($currency !== 'KES') {
            throw ValidationException::withMessages([
                'currency' => "M-Pesa STK Push supports KES accounts only (account currency: {$currency}).",
            ]);
        }

        $invoice = null;
        if (! empty($data['invoice_id'])) {
            $invoice = Invoice::whereKey((int) $data['invoice_id'])->first();
            if (! $invoice || (int) $invoice->student_profile_id !== (int) $student->id) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'Selected invoice does not belong to this student account.',
                ]);
            }
            if (! in_array($invoice->status, InvoiceStatus::openDbValues(), true)) {
                throw ValidationException::withMessages([
                    'invoice_id' => 'Only issued, partially paid, or overdue invoices can accept M-Pesa payment.',
                ]);
            }
        }

        $idempotencyKey = isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
            ? trim((string) $data['idempotency_key'])
            : null;

        if ($idempotencyKey !== null) {
            $existingIdem = MpesaTransaction::where('idempotency_key', $idempotencyKey)->first();
            if ($existingIdem) {
                if ((int) $existingIdem->student_profile_id !== (int) $student->id) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'Idempotency key belongs to another student request.',
                    ]);
                }

                return $existingIdem->load(['student', 'invoice', 'payment']);
            }
        }

        $phone = $this->provider->normalizePhoneNumber((string) ($data['phone_number'] ?? $student->phone ?? ''));
        $accountReference = $invoice?->invoice_number
            ?: ($account->account_number ?: $student->admission_number);

        $description = isset($data['description']) && trim((string) $data['description']) !== ''
            ? trim((string) $data['description'])
            : ($invoice ? "Payment {$invoice->invoice_number}" : "Fee Payment {$student->admission_number}");

        // Reserve the idempotency slot before making any external network call to prevent double-charging.
        $reservedTx = DB::transaction(function () use (
            $idempotencyKey,
            $student,
            $account,
            $invoice,
            $phone,
            $accountReference,
            $amountStr,
            $currency,
            $actor
        ) {
            if ($idempotencyKey !== null) {
                $existing = MpesaTransaction::where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
                if ($existing) {
                    return ['reused' => true, 'tx' => $existing];
                }
            }

            $placeholder = MpesaTransaction::create([
                'transaction_mode' => 'stk_push',
                'merchant_request_id' => null,
                'checkout_request_id' => null,
                'idempotency_key' => $idempotencyKey,
                'student_profile_id' => $student->id,
                'student_account_id' => $account->id,
                'invoice_id' => $invoice?->id,
                'phone_number' => $phone,
                'account_reference' => $accountReference,
                'amount' => $amountStr,
                'expected_amount' => $amountStr,
                'currency' => $currency,
                'environment' => $this->provider->mode(),
                'status' => 'pending',
                'reconciliation_status' => 'pending',
                'initiated_by' => $actor->id,
            ]);

            return ['reused' => false, 'tx' => $placeholder];
        });

        if ($reservedTx['reused']) {
            return $reservedTx['tx']->fresh(['student', 'invoice', 'payment']);
        }

        /** @var MpesaTransaction $tx */
        $tx = $reservedTx['tx'];

        try {
            $gatewayRes = $this->provider->initiatePayment([
                'phone_number' => $phone,
                'amount' => $amountStr,
                'account_reference' => $accountReference,
                'description' => $description,
            ]);
        } catch (\Throwable $e) {
            $tx->update([
                'status' => 'failed',
                'reconciliation_status' => 'failed',
                'result_desc' => \Illuminate\Support\Str::limit($e->getMessage(), 250),
            ]);
            throw $e;
        }

        $tx->update([
            'merchant_request_id' => $gatewayRes['merchant_request_id'],
            'checkout_request_id' => $gatewayRes['checkout_request_id'],
            'phone_number' => $gatewayRes['phone_number'],
            'environment' => $gatewayRes['environment'],
            'status' => 'initiated',
            'reconciliation_status' => 'pending',
            'result_code' => $gatewayRes['response_code'],
            'result_desc' => $gatewayRes['customer_message'],
            'raw_request' => $gatewayRes['sanitized_request'],
            'raw_query' => $gatewayRes['raw_response'],
        ]);

        $this->auditService->log(
            'mpesa_stk_initiated',
            $tx,
            [],
            [
                'checkout_request_id' => $tx->checkout_request_id,
                'student_profile_id' => $student->id,
                'invoice_id' => $invoice?->id,
                'amount' => $tx->amount,
                'environment' => $tx->environment,
            ],
            "Initiated M-Pesa STK Push ({$tx->currency} {$tx->amount}) for {$student->admission_number}"
        );

        return $tx->fresh(['student', 'invoice', 'payment']);
    }

    /**
     * Receive and verify Daraja STK Push Callback webhook without trusting callback claims alone.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleStkCallback(array $payload, Request $request): array
    {
        if ($authErr = $this->provider->validateWebhookAuthenticity($request)) {
            $this->auditService->log('mpesa_webhook_rejected', null, [], ['reason' => $authErr], $authErr);
            abort(401, $authErr);
        }

        $stk = $payload['Body']['stkCallback'] ?? null;
        if (! is_array($stk) || empty($stk['CheckoutRequestID'])) {
            throw ValidationException::withMessages([
                'callback' => 'Malformed M-Pesa STK callback payload.',
            ]);
        }

        $checkoutId = trim((string) $stk['CheckoutRequestID']);
        $merchantId = trim((string) ($stk['MerchantRequestID'] ?? ''));
        $resultCode = (string) ($stk['ResultCode'] ?? '');
        $resultDesc = trim((string) ($stk['ResultDesc'] ?? ''));
        $meta = $this->extractCallbackMetadata($stk['CallbackMetadata']['Item'] ?? []);
        $sanitizedCallback = $this->provider->sanitizePayload($payload);

        $phaseOne = DB::transaction(function () use ($checkoutId, $merchantId, $resultCode, $resultDesc, $meta, $sanitizedCallback) {
            $tx = MpesaTransaction::where('checkout_request_id', $checkoutId)->lockForUpdate()->first();
            if (! $tx) {
                $this->auditService->log(
                    'mpesa_stk_unknown_callback',
                    null,
                    [],
                    ['checkout_request_id' => $checkoutId, 'result_code' => $resultCode],
                    "Received M-Pesa callback for unknown CheckoutRequestID {$checkoutId}"
                );

                return ['outcome' => 'unknown'];
            }

            if ($tx->payment_id !== null || ($tx->status === 'completed' && $tx->mpesa_receipt_number !== null)) {
                if ($resultCode !== '0') {
                    $tx->update([
                        'reconciliation_status' => 'conflict',
                        'resolution_notes' => trim(($tx->resolution_notes ? $tx->resolution_notes."\n" : '')."Late non-zero callback ({$resultCode}: {$resultDesc}) arrived after payment already settled."),
                    ]);
                    $this->auditService->log(
                        'mpesa_stk_conflicting_callback',
                        $tx,
                        [],
                        ['result_code' => $resultCode, 'payment_id' => $tx->payment_id],
                        "Conflicting M-Pesa callback arrived after settlement for CheckoutRequestID {$checkoutId}"
                    );
                }

                return ['outcome' => 'already_processed', 'tx_id' => $tx->id, 'payment_id' => $tx->payment_id];
            }

            $receipt = isset($meta['mpesa_receipt_number']) && trim((string) $meta['mpesa_receipt_number']) !== ''
                ? trim((string) $meta['mpesa_receipt_number'])
                : null;
            $cbAmt = isset($meta['amount']) ? Money::fromDecimalString((string) $meta['amount']) : null;
            $cbPhone = isset($meta['phone_number']) ? (string) $meta['phone_number'] : $tx->phone_number;
            $txTime = isset($meta['transaction_date']) ? $this->provider->parseDarajaTimestamp($meta['transaction_date']) : now();

            if ($resultCode !== '0') {
                $mapped = match ($resultCode) {
                    '1032' => 'cancelled',
                    '1037' => 'timeout',
                    default => 'failed',
                };
                $tx->update([
                    'merchant_request_id' => $merchantId !== '' ? $merchantId : $tx->merchant_request_id,
                    'status' => $mapped,
                    'reconciliation_status' => 'failed',
                    'result_code' => $resultCode,
                    'result_desc' => $resultDesc ?: 'Transaction failed at provider.',
                    'callback_received_at' => now(),
                    'raw_callback' => $sanitizedCallback,
                ]);
                $this->auditService->log(
                    'mpesa_stk_failed',
                    $tx,
                    [],
                    ['status' => $mapped, 'result_code' => $resultCode, 'result_desc' => $resultDesc],
                    "M-Pesa STK Push {$mapped} ({$resultCode}) for {$tx->account_reference}"
                );

                return ['outcome' => $mapped, 'tx_id' => $tx->id];
            }

            if ($receipt === null || $cbAmt === null || ! Money::isPositive($cbAmt)) {
                $tx->update([
                    'status' => 'pending_verification',
                    'reconciliation_status' => 'pending',
                    'result_code' => $resultCode,
                    'result_desc' => 'Callback missing M-Pesa receipt number or valid amount; requires verification.',
                    'callback_received_at' => now(),
                    'raw_callback' => $sanitizedCallback,
                ]);

                return ['outcome' => 'missing_metadata', 'tx_id' => $tx->id];
            }

            $expected = Money::fromDecimalString($tx->expected_amount ?? $tx->amount);
            if (Money::compare($cbAmt, $expected) !== 0) {
                $tx->update([
                    'status' => 'amount_mismatch',
                    'reconciliation_status' => 'amount_mismatch',
                    'result_code' => $resultCode,
                    'result_desc' => "Callback amount KES {$cbAmt} differs from initiated KES {$expected}.",
                    'callback_received_at' => now(),
                    'transaction_time' => $txTime,
                    'phone_number' => $cbPhone,
                    'raw_callback' => $sanitizedCallback,
                ]);
                $this->auditService->log(
                    'mpesa_stk_amount_mismatch',
                    $tx,
                    ['expected' => $expected],
                    ['received' => $cbAmt, 'receipt' => $receipt],
                    "M-Pesa amount mismatch: expected KES {$expected}, callback reported KES {$cbAmt}"
                );

                return ['outcome' => 'amount_mismatch', 'tx_id' => $tx->id];
            }

            // Duplicate provider receipt guard across transactions & existing confirmed payments
            $dupTx = MpesaTransaction::where('mpesa_receipt_number', $receipt)->where('id', '!=', $tx->id)->exists();
            $dupPayment = Payment::withTrashed()->where('external_reference', $receipt)->orWhere('reference_number', $receipt)->exists();
            if ($dupTx || $dupPayment) {
                $tx->update([
                    'status' => 'duplicate',
                    'reconciliation_status' => 'duplicate',
                    'result_code' => $resultCode,
                    'result_desc' => "Duplicate provider receipt '{$receipt}' detected.",
                    'callback_received_at' => now(),
                    'raw_callback' => $sanitizedCallback,
                ]);
                $this->auditService->log(
                    'mpesa_duplicate_receipt',
                    $tx,
                    [],
                    ['mpesa_receipt_number' => $receipt],
                    "Blocked duplicate M-Pesa receipt '{$receipt}' on CheckoutRequestID {$checkoutId}"
                );

                return ['outcome' => 'duplicate', 'tx_id' => $tx->id];
            }

            $tx->update([
                'merchant_request_id' => $merchantId !== '' ? $merchantId : $tx->merchant_request_id,
                'mpesa_receipt_number' => $receipt,
                'phone_number' => $cbPhone,
                'transaction_time' => $txTime,
                'callback_received_at' => now(),
                'status' => 'pending_verification',
                'reconciliation_status' => 'pending',
                'result_code' => $resultCode,
                'result_desc' => $resultDesc ?: 'Callback received; awaiting server-side provider query verification.',
                'raw_callback' => $sanitizedCallback,
            ]);

            return ['outcome' => 'needs_verification', 'tx_id' => $tx->id, 'receipt' => $receipt, 'amount' => $cbAmt];
        });

        if ($phaseOne['outcome'] !== 'needs_verification') {
            return $phaseOne;
        }

        // Perform Daraja stkpushquery outside DB lock before finalizing confirmed payment
        $tx = MpesaTransaction::findOrFail($phaseOne['tx_id']);
        $requireQueryVerify = (bool) config('services.mpesa.verify_stk_via_query', true);

        if ($requireQueryVerify) {
            return $this->verifyAndFinalizeTx($tx, null, allowCallbackOnlyFallback: false);
        }

        return $this->finalizeConfirmedMpesaTransaction($tx, $this->provider->mode().'_callback', [], null);
    }

    /**
     * Authoritative query check via Daraja `stkpushquery` (invoked manually by staff/student or callback verification).
     *
     * @return array<string, mixed>
     */
    public function verifyStkStatus(MpesaTransaction $tx, ?User $actor = null): array
    {
        if ($tx->payment_id !== null) {
            return [
                'outcome' => 'already_processed',
                'transaction' => $tx->fresh(['student', 'invoice', 'payment']),
            ];
        }

        if ($tx->transaction_mode !== 'stk_push' || empty($tx->checkout_request_id)) {
            throw ValidationException::withMessages([
                'transaction' => 'Daraja STK query verification applies only to STK Push requests with a CheckoutRequestID.',
            ]);
        }

        return $this->verifyAndFinalizeTx($tx, $actor, allowCallbackOnlyFallback: false);
    }

    /**
     * Handle Daraja C2B Validation URL before accepting Paybill funds.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleC2bValidation(array $payload, Request $request): array
    {
        if ($authErr = $this->provider->validateWebhookAuthenticity($request)) {
            $this->auditService->log('mpesa_c2b_validation_rejected', null, [], ['reason' => $authErr], $authErr);
            abort(401, $authErr);
        }

        $billRef = trim((string) ($payload['BillRefNumber'] ?? ''));
        $amount = Money::fromDecimalString((string) ($payload['TransAmount'] ?? '0'));
        if (! Money::isPositive($amount)) {
            return ['ResultCode' => 'C2B00013', 'ResultDesc' => 'Invalid Amount'];
        }

        $resolved = $this->resolveAccountAndInvoiceFromReference($billRef);
        if ($resolved['status'] !== 'matched') {
            return ['ResultCode' => 'C2B00012', 'ResultDesc' => 'Invalid Account Reference'];
        }

        /** @var StudentProfile $student */
        $student = $resolved['student'];
        $acctStatus = $student->studentAccount?->status instanceof StudentAccountStatus
            ? $student->studentAccount->status
            : StudentAccountStatus::tryFrom((string) ($student->studentAccount?->status ?? 'active'));

        if ($acctStatus === StudentAccountStatus::CLOSED) {
            return ['ResultCode' => 'C2B00016', 'ResultDesc' => 'Student financial account is closed'];
        }

        return ['ResultCode' => 0, 'ResultDesc' => 'Accepted'];
    }

    /**
     * Handle Daraja C2B Confirmation URL with idempotent TransID protection and safe unmatched staging.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleC2bConfirmation(array $payload, Request $request): array
    {
        if ($authErr = $this->provider->validateWebhookAuthenticity($request)) {
            $this->auditService->log('mpesa_c2b_webhook_rejected', null, [], ['reason' => $authErr], $authErr);
            abort(401, $authErr);
        }

        $configuredShortcode = trim((string) config('services.mpesa.shortcode', ''));
        $incomingShortcode = trim((string) ($payload['BusinessShortCode'] ?? ''));
        if ($configuredShortcode !== '' && $incomingShortcode !== '' && $incomingShortcode !== $configuredShortcode) {
            $this->auditService->log(
                'mpesa_c2b_shortcode_mismatch',
                null,
                [],
                ['incoming_shortcode' => $incomingShortcode],
                'Rejected M-Pesa C2B callback with unexpected BusinessShortCode.'
            );
            throw ValidationException::withMessages([
                'BusinessShortCode' => 'M-Pesa C2B BusinessShortCode does not match the configured institutional Paybill.',
            ]);
        }

        $transId = trim((string) ($payload['TransID'] ?? ''));
        if ($transId === '') {
            throw ValidationException::withMessages([
                'TransID' => 'M-Pesa TransID is required on C2B confirmation.',
            ]);
        }

        $amount = Money::fromDecimalString((string) ($payload['TransAmount'] ?? '0'));
        if (! Money::isPositive($amount)) {
            throw ValidationException::withMessages([
                'TransAmount' => 'M-Pesa C2B transaction amount must be positive.',
            ]);
        }

        $billRef = trim((string) ($payload['BillRefNumber'] ?? ''));
        $phone = trim((string) ($payload['MSISDN'] ?? ''));
        $payerName = trim(implode(' ', array_filter([
            $payload['FirstName'] ?? '',
            $payload['MiddleName'] ?? '',
            $payload['LastName'] ?? '',
        ])));
        $txTime = $this->provider->parseDarajaTimestamp($payload['TransTime'] ?? null);
        $currency = strtoupper(trim((string) ($payload['Currency'] ?? 'KES')));
        $sanitized = $this->provider->sanitizePayload($payload);

        return DB::transaction(function () use ($transId, $amount, $billRef, $phone, $payerName, $txTime, $currency, $sanitized) {
            $existingTx = MpesaTransaction::where('mpesa_receipt_number', $transId)->lockForUpdate()->first();
            if ($existingTx) {
                return [
                    'ResultCode' => 0,
                    'ResultDesc' => 'Confirmation already processed',
                    'already_processed' => true,
                    'transaction_id' => $existingTx->id,
                    'payment_id' => $existingTx->payment_id,
                ];
            }

            if (Payment::withTrashed()->where('external_reference', $transId)->orWhere('reference_number', $transId)->lockForUpdate()->exists()) {
                $tx = MpesaTransaction::create([
                    'transaction_mode' => 'c2b',
                    'mpesa_receipt_number' => null,
                    'phone_number' => $phone ?: null,
                    'payer_name' => $payerName ?: null,
                    'account_reference' => $billRef ?: null,
                    'amount' => $amount,
                    'currency' => $currency,
                    'environment' => $this->provider->mode(),
                    'status' => 'duplicate',
                    'reconciliation_status' => 'duplicate',
                    'result_code' => '0',
                    'result_desc' => "Duplicate TransID '{$transId}' matches existing payment.",
                    'transaction_time' => $txTime,
                    'callback_received_at' => now(),
                    'raw_callback' => $sanitized,
                ]);

                return [
                    'ResultCode' => 0,
                    'ResultDesc' => 'Duplicate transaction staged for reconciliation',
                    'duplicate' => true,
                    'transaction_id' => $tx->id,
                ];
            }

            $resolved = $this->resolveAccountAndInvoiceFromReference($billRef);
            $student = $resolved['student'] ?? null;
            /** @var Invoice|null $invoice */
            $invoice = $resolved['invoice'] ?? null;

            $canAutoPost = $resolved['status'] === 'matched' && $student !== null && $currency === 'KES';
            if ($canAutoPost) {
                $acctStatus = $student->studentAccount?->status instanceof StudentAccountStatus
                    ? $student->studentAccount->status
                    : StudentAccountStatus::tryFrom((string) ($student->studentAccount?->status ?? 'active'));
                if ($acctStatus === StudentAccountStatus::CLOSED) {
                    $canAutoPost = false;
                    $resolved['reason'] = 'Matched student financial account is closed.';
                }
            }

            if (! $canAutoPost) {
                $reconStatus = $resolved['status'] === 'ambiguous'
                    ? 'reference_mismatch'
                    : ($currency !== 'KES' ? 'amount_mismatch' : 'unmatched');

                $tx = MpesaTransaction::create([
                    'transaction_mode' => 'c2b',
                    'mpesa_receipt_number' => $transId,
                    'student_profile_id' => $student?->id,
                    'student_account_id' => $student?->studentAccount?->id,
                    'invoice_id' => $invoice?->id,
                    'phone_number' => $phone ?: null,
                    'payer_name' => $payerName ?: null,
                    'account_reference' => $billRef ?: null,
                    'amount' => $amount,
                    'expected_amount' => $amount,
                    'currency' => $currency,
                    'environment' => $this->provider->mode(),
                    'verification_mode' => 'c2b_webhook',
                    'status' => 'unmatched',
                    'reconciliation_status' => $reconStatus,
                    'result_code' => '0',
                    'result_desc' => $resolved['reason'] ?? 'Unmatched Paybill account reference.',
                    'transaction_time' => $txTime,
                    'callback_received_at' => now(),
                    'raw_callback' => $sanitized,
                ]);

                $this->auditService->log(
                    'mpesa_c2b_staged_unmatched',
                    $tx,
                    [],
                    ['trans_id' => $transId, 'bill_ref' => $billRef, 'amount' => $amount, 'reason' => $tx->result_desc],
                    "Staged unmatched M-Pesa C2B payment {$transId} ({$currency} {$amount}) for reconciliation"
                );

                return [
                    'ResultCode' => 0,
                    'ResultDesc' => 'Accepted into reconciliation queue',
                    'reconciliation_status' => $reconStatus,
                    'transaction_id' => $tx->id,
                ];
            }

            $tx = MpesaTransaction::create([
                'transaction_mode' => 'c2b',
                'mpesa_receipt_number' => $transId,
                'student_profile_id' => $student->id,
                'student_account_id' => $student->studentAccount?->id ?? $this->accountService->ensureAccountForStudent($student->id, null)->id,
                'invoice_id' => $invoice?->id,
                'phone_number' => $phone ?: null,
                'payer_name' => $payerName ?: null,
                'account_reference' => $billRef,
                'amount' => $amount,
                'expected_amount' => $amount,
                'currency' => $currency,
                'environment' => $this->provider->mode(),
                'verification_mode' => 'c2b_webhook',
                'status' => 'verified',
                'reconciliation_status' => 'matched',
                'result_code' => '0',
                'result_desc' => 'C2B Paybill payment verified and matched cleanly.',
                'transaction_time' => $txTime,
                'callback_received_at' => now(),
                'verified_at' => now(),
                'raw_callback' => $sanitized,
            ]);

            $payment = $this->paymentService->recordVerifiedProviderPayment([
                'student_profile_id' => $student->id,
                'invoice_id' => $invoice?->id,
                'amount' => $amount,
                'currency' => $currency,
                'payment_method' => PaymentMethod::MPESA_C2B->value,
                'provider' => 'mpesa_c2b',
                'external_reference' => $transId,
                'reference_number' => $transId,
                'idempotency_key' => 'mpesa-c2b-'.$transId,
                'payer_phone' => $phone ?: null,
                'payer_name' => $payerName ?: null,
                'payment_date' => $txTime,
                'verification_status' => PaymentVerificationStatus::GATEWAY_VERIFIED->value,
                'description' => "M-Pesa Paybill C2B ({$billRef})",
                'provider_metadata' => [
                    'mpesa_transaction_id' => $tx->id,
                    'transaction_mode' => 'c2b',
                    'bill_ref_number' => $billRef,
                ],
            ]);

            $tx->update([
                'payment_id' => $payment->id,
                'status' => 'completed',
                'reconciliation_status' => 'reconciled',
                'reconciled_at' => now(),
            ]);

            return [
                'ResultCode' => 0,
                'ResultDesc' => 'Confirmed and posted',
                'transaction_id' => $tx->id,
                'payment_id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
            ];
        });
    }

    /**
     * Resolve unambiguous student profile & optional target invoice from a Paybill/Account reference string.
     *
     * @return array{status: 'matched'|'unmatched'|'ambiguous', student: ?StudentProfile, invoice: ?Invoice, reason: ?string}
     */
    public function resolveAccountAndInvoiceFromReference(string $ref): array
    {
        $clean = strtoupper(trim($ref));
        if ($clean === '') {
            return ['status' => 'unmatched', 'student' => null, 'invoice' => null, 'reason' => 'Blank account reference.'];
        }

        // 1. Exact Invoice Number (e.g. INV-2026-000001)
        if (str_starts_with($clean, 'INV-')) {
            $invoices = Invoice::with('student.studentAccount')
                ->whereRaw('UPPER(invoice_number) = ?', [$clean])
                ->get();
            if ($invoices->count() === 1) {
                $inv = $invoices->first();
                if ($inv->student && ! $inv->student->trashed()) {
                    return ['status' => 'matched', 'student' => $inv->student, 'invoice' => $inv, 'reason' => null];
                }
            }
        }

        // 2. Exact Student Account Number (e.g. FIN-STU-00001)
        if (str_starts_with($clean, 'FIN-STU-')) {
            $accounts = StudentAccount::with('student')
                ->whereRaw('UPPER(account_number) = ?', [$clean])
                ->get();
            if ($accounts->count() === 1 && $accounts->first()->student && ! $accounts->first()->student->trashed()) {
                return ['status' => 'matched', 'student' => $accounts->first()->student, 'invoice' => null, 'reason' => null];
            }
        }

        // 3. Exact Student Admission Number (e.g. EMI/2026/0001)
        $students = StudentProfile::with('studentAccount')
            ->whereNull('deleted_at')
            ->whereRaw('UPPER(admission_number) = ?', [$clean])
            ->get();

        if ($students->count() === 1) {
            return ['status' => 'matched', 'student' => $students->first(), 'invoice' => null, 'reason' => null];
        }
        if ($students->count() > 1) {
            return ['status' => 'ambiguous', 'student' => null, 'invoice' => null, 'reason' => 'Multiple students matched account reference.'];
        }

        return ['status' => 'unmatched', 'student' => null, 'invoice' => null, 'reason' => "No active student or invoice matched reference '{$ref}'."];
    }

    /**
     * @return array<string, mixed>
     */
    private function verifyAndFinalizeTx(MpesaTransaction $tx, ?User $actor, bool $allowCallbackOnlyFallback): array
    {
        $verify = $this->provider->verifyTransaction((string) $tx->checkout_request_id, [
            'mpesa_receipt_number' => $tx->mpesa_receipt_number,
            'amount' => $tx->expected_amount ?? $tx->amount,
        ]);

        if (! ($verify['verified'] ?? false)) {
            return DB::transaction(function () use ($tx, $verify, $actor) {
                $locked = MpesaTransaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
                if ($locked->payment_id !== null) {
                    return ['outcome' => 'already_processed', 'transaction' => $locked->fresh(['student', 'invoice', 'payment'])];
                }

                $newStatus = ($verify['status'] ?? 'pending_verification') === 'unverified'
                    ? 'pending_verification'
                    : (string) ($verify['status'] ?? 'pending_verification');

                $reconStatus = in_array($newStatus, ['failed', 'cancelled', 'timeout'], true) ? 'failed' : 'pending';

                $locked->update([
                    'status' => $newStatus,
                    'reconciliation_status' => $reconStatus,
                    'result_code' => $verify['result_code'] ?? $locked->result_code,
                    'result_desc' => $verify['result_desc'] ?: $locked->result_desc,
                    'raw_query' => ! empty($verify['raw']) ? $verify['raw'] : $locked->raw_query,
                ]);

                $this->auditService->log(
                    'mpesa_stk_verification_unconfirmed',
                    $locked,
                    [],
                    ['status' => $newStatus, 'result_code' => $verify['result_code'] ?? null, 'actor_id' => $actor?->id],
                    "M-Pesa STK query did not confirm payment: {$locked->result_desc}"
                );

                return [
                    'outcome' => $newStatus,
                    'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
                ];
            });
        }

        if (isset($verify['amount']) && is_numeric($verify['amount'])) {
            $verifiedAmt = Money::fromDecimalString((string) $verify['amount']);
            $expectedAmt = Money::fromDecimalString($tx->expected_amount ?? $tx->amount);
            if (Money::compare($verifiedAmt, $expectedAmt) !== 0) {
                return DB::transaction(function () use ($tx, $verify, $verifiedAmt, $expectedAmt) {
                    $locked = MpesaTransaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
                    if ($locked->payment_id !== null) {
                        return ['outcome' => 'already_processed', 'transaction' => $locked->fresh(['student', 'invoice', 'payment'])];
                    }
                    $locked->update([
                        'status' => 'amount_mismatch',
                        'reconciliation_status' => 'amount_mismatch',
                        'result_desc' => "Query amount KES {$verifiedAmt} differs from initiated KES {$expectedAmt}.",
                        'raw_query' => ! empty($verify['raw']) ? $verify['raw'] : $locked->raw_query,
                    ]);

                    return [
                        'outcome' => 'amount_mismatch',
                        'tx_id' => $locked->id,
                        'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
                    ];
                });
            }
        }

        return $this->finalizeConfirmedMpesaTransaction(
            $tx,
            (string) ($verify['verification_mode'] ?? 'sandbox_query'),
            is_array($verify['raw'] ?? null) ? $verify['raw'] : [],
            $actor,
            $verify['mpesa_receipt_number'] ?? null
        );
    }

    /**
     * @param  array<string, mixed>  $rawQuery
     * @return array<string, mixed>
     */
    private function finalizeConfirmedMpesaTransaction(
        MpesaTransaction $tx,
        string $verificationMode,
        array $rawQuery,
        ?User $actor,
        ?string $verifiedReceipt = null
    ): array {
        return DB::transaction(function () use ($tx, $verificationMode, $rawQuery, $actor, $verifiedReceipt) {
            $locked = MpesaTransaction::whereKey($tx->id)->lockForUpdate()->firstOrFail();
            if ($locked->payment_id !== null) {
                return [
                    'outcome' => 'already_processed',
                    'tx_id' => $locked->id,
                    'payment_id' => $locked->payment_id,
                    'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
                ];
            }

            $receipt = $verifiedReceipt ?: $locked->mpesa_receipt_number;
            if ($receipt === null || trim($receipt) === '') {
                $locked->update([
                    'status' => 'pending_verification',
                    'reconciliation_status' => 'pending',
                    'result_desc' => 'Verified query did not include an M-Pesa receipt number; retained for manual review.',
                    'raw_query' => ! empty($rawQuery) ? $rawQuery : $locked->raw_query,
                ]);

                return [
                    'outcome' => 'pending_verification',
                    'tx_id' => $locked->id,
                    'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
                ];
            }

            $dup = Payment::withTrashed()->where('external_reference', $receipt)->orWhere('reference_number', $receipt)->lockForUpdate()->first();
            if ($dup) {
                $locked->update([
                    'status' => 'duplicate',
                    'reconciliation_status' => 'duplicate',
                    'raw_query' => ! empty($rawQuery) ? $rawQuery : $locked->raw_query,
                    'result_desc' => "Receipt '{$receipt}' already exists on payment #{$dup->id}.",
                ]);

                return [
                    'outcome' => 'duplicate',
                    'tx_id' => $locked->id,
                    'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
                ];
            }

            $payment = $this->paymentService->recordVerifiedProviderPayment([
                'student_profile_id' => $locked->student_profile_id,
                'invoice_id' => $locked->invoice_id,
                'amount' => $locked->amount,
                'currency' => $locked->currency,
                'payment_method' => PaymentMethod::MPESA_STK->value,
                'provider' => 'mpesa_stk',
                'external_reference' => $receipt,
                'reference_number' => $receipt,
                'idempotency_key' => 'mpesa-stk-'.($locked->checkout_request_id ?: $locked->id),
                'payer_phone' => $locked->phone_number,
                'payer_name' => $locked->payer_name,
                'payment_date' => $locked->transaction_time ?: now(),
                'verification_status' => PaymentVerificationStatus::GATEWAY_VERIFIED->value,
                'verified_by' => $actor?->id,
                'reconciled_by' => $actor?->id,
                'description' => "M-Pesa STK Push ({$locked->account_reference})",
                'provider_metadata' => [
                    'mpesa_transaction_id' => $locked->id,
                    'checkout_request_id' => $locked->checkout_request_id,
                    'merchant_request_id' => $locked->merchant_request_id,
                    'verification_mode' => $verificationMode,
                ],
            ], $actor);

            $locked->update([
                'mpesa_receipt_number' => $receipt,
                'payment_id' => $payment->id,
                'verification_mode' => $verificationMode,
                'status' => 'completed',
                'reconciliation_status' => 'reconciled',
                'verified_at' => now(),
                'verified_by' => $actor?->id,
                'reconciled_at' => now(),
                'reconciled_by' => $actor?->id,
                'raw_query' => ! empty($rawQuery) ? $rawQuery : $locked->raw_query,
            ]);

            return [
                'outcome' => 'completed',
                'tx_id' => $locked->id,
                'payment_id' => $payment->id,
                'receipt_number' => $payment->receipt_number,
                'transaction' => $locked->fresh(['student', 'invoice', 'payment']),
            ];
        });
    }

    /**
     * @param  array<int, mixed>  $items
     * @return array<string, mixed>
     */
    private function extractCallbackMetadata(array $items): array
    {
        $out = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! isset($item['Name'])) {
                continue;
            }
            $name = (string) $item['Name'];
            $val = $item['Value'] ?? null;
            match ($name) {
                'Amount' => $out['amount'] = $val,
                'MpesaReceiptNumber' => $out['mpesa_receipt_number'] = $val,
                'TransactionDate' => $out['transaction_date'] = $val,
                'PhoneNumber' => $out['phone_number'] = $val,
                default => null,
            };
        }

        return $out;
    }
}
