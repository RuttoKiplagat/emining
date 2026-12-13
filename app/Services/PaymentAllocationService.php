<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentVerificationStatus;
use App\Enums\StudentAccountStatus;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentAllocationService
{
    public function __construct(
        private AuditService $auditService,
        private StudentAccountService $accountService,
        private StudentLedgerService $ledgerService
    ) {}

    /**
     * Paginated list of payments with institutional stats and filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, mixed>, currency: string}
     */
    public function list(array $filters, User $viewer): array
    {
        $query = Payment::query()
            ->with([
                'student:id,user_id,admission_number,first_name,last_name,program_id,status,deleted_at',
                'student.program:id,code,name',
                'studentAccount:id,student_profile_id,account_number,currency,status',
                'invoice:id,invoice_number,description,amount,amount_paid,balance,status',
                'allocations.invoice:id,invoice_number,description,amount,amount_paid,balance,status',
                'processor:id,name,username',
                'creator:id,name,username',
            ])
            ->withCount('allocations');

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (! empty($filters['student_profile_id'])) {
            $query->where('student_profile_id', (int) $filters['student_profile_id']);
        }

        if (! empty($filters['admission_number'])) {
            $adm = trim((string) $filters['admission_number']);
            $query->where(function ($q) use ($adm) {
                $q->where('admission_number_snapshot', 'like', "%{$adm}%")
                    ->orWhereHas('student', fn ($sq) => $sq->where('admission_number', 'like', "%{$adm}%"));
            });
        }

        if (! empty($filters['receipt_number'])) {
            $rcp = trim((string) $filters['receipt_number']);
            $query->where('receipt_number', 'like', "%{$rcp}%");
        }

        if (! empty($filters['reference_number'])) {
            $ref = trim((string) $filters['reference_number']);
            $query->where(function ($q) use ($ref) {
                $q->where('reference_number', 'like', "%{$ref}%")
                    ->orWhere('external_reference', 'like', "%{$ref}%");
            });
        }

        if (! empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $query->where('payment_method', (string) $filters['payment_method']);
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['allocation_status']) && $filters['allocation_status'] !== 'all') {
            $allocState = (string) $filters['allocation_status'];
            if ($allocState === 'unallocated') {
                $query->where('status', PaymentStatus::COMPLETED->value)
                    ->where('allocated_amount', '<=', 0)
                    ->where('amount', '>', 0);
            } elseif ($allocState === 'partial') {
                $query->where('status', PaymentStatus::COMPLETED->value)
                    ->where('allocated_amount', '>', 0)
                    ->where('unallocated_amount', '>', 0);
            } elseif ($allocState === 'allocated') {
                $query->where('status', PaymentStatus::COMPLETED->value)
                    ->where('unallocated_amount', '<=', 0)
                    ->where('allocated_amount', '>', 0);
            }
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('payment_date', '>=', (string) $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('payment_date', '<=', (string) $filters['date_to']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $paginator = $query->orderByDesc('payment_date')->orderByDesc('id')->paginate($perPage);

        return [
            'items' => $paginator,
            'stats' => $this->getStats(),
            'currency' => $this->defaultCurrency(),
        ];
    }

    /**
     * Authoritative payment & allocation statistics computed with bcmath.
     *
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        $completed = Payment::query()
            ->where('status', PaymentStatus::COMPLETED->value)
            ->withCount('allocations')
            ->get(['id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount', 'payment_date']);

        $totalCollected = '0.00';
        $totalAllocated = '0.00';
        $totalUnallocated = '0.00';
        $todayCollected = '0.00';
        $today = now()->toDateString();
        $unallocatedCount = 0;

        foreach ($completed as $p) {
            $amt = Money::fromDecimalString($p->amount ?? '0.00');
            $alloc = Money::fromDecimalString($p->allocated_amount ?? '0.00');
            $hasAlloc = (int) ($p->allocations_count ?? 0) > 0;

            if (! $hasAlloc && ! Money::isPositive($alloc) && $p->invoice_id === null && ! Money::isPositive($p->unallocated_amount ?? '0.00')) {
                $unalloc = $amt;
            } elseif ($p->unallocated_amount !== null && (Money::isPositive($p->unallocated_amount) || Money::isPositive($alloc) || $p->invoice_id !== null)) {
                $unalloc = Money::fromDecimalString($p->unallocated_amount);
            } else {
                $unalloc = Money::maxZero(Money::sub($amt, $alloc));
            }

            $totalCollected = Money::add($totalCollected, $amt);
            $totalAllocated = Money::add($totalAllocated, $alloc);
            $totalUnallocated = Money::add($totalUnallocated, $unalloc);
            if ($p->payment_date?->format('Y-m-d') === $today) {
                $todayCollected = Money::add($todayCollected, $amt);
            }
            if (Money::isPositive($unalloc)) {
                $unallocatedCount++;
            }
        }

        return [
            'total_payments' => $completed->count(),
            'total_collected' => Money::toFloat($totalCollected),
            'total_allocated' => Money::toFloat($totalAllocated),
            'total_unallocated' => Money::toFloat($totalUnallocated),
            'unallocated_count' => $unallocatedCount,
            'today_collected' => Money::toFloat($todayCollected),
        ];
    }

    /**
     * Lookups for the Stage 6.3 manual payment recording and invoice allocation UI.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getRecordingLookups(array $filters = []): array
    {
        $studentsQuery = StudentProfile::query()
            ->whereHas('studentAccount', fn ($q) => $q->whereNull('deleted_at')->where('status', '!=', StudentAccountStatus::CLOSED->value))
            ->with([
                'studentAccount:id,student_profile_id,account_number,balance,currency,status',
                'program:id,code,name',
            ])
            ->orderBy('admission_number');

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $studentsQuery->where(function ($q) use ($term) {
                $q->where('admission_number', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%");
            });
        }

        $students = $studentsQuery->limit(250)->get()->map(fn (StudentProfile $s) => [
            'id' => $s->id,
            'admission_number' => $s->admission_number,
            'full_name' => trim($s->first_name.' '.$s->last_name),
            'program_name' => $s->program ? "{$s->program->code} — {$s->program->name}" : null,
            'account_id' => $s->studentAccount?->id,
            'account_number' => $s->studentAccount?->account_number,
            'account_status' => $s->studentAccount?->status instanceof \BackedEnum
                ? $s->studentAccount->status->value
                : (string) ($s->studentAccount?->status ?? 'active'),
            'balance' => round((float) ($s->studentAccount?->balance ?? 0), 2),
            'currency' => $s->studentAccount?->currency ?: $this->defaultCurrency(),
        ])->values()->all();

        $openInvoices = [];
        if (! empty($filters['student_profile_id'])) {
            $openInvoices = $this->getStudentOpenInvoices((int) $filters['student_profile_id'])['invoices'];
        }

        return [
            'default_currency' => $this->defaultCurrency(),
            'payment_methods' => PaymentMethod::manualOptions(),
            'all_payment_methods' => PaymentMethod::filterOptions(),
            'students' => $students,
            'open_invoices' => $openInvoices,
        ];
    }

    /**
     * Load all open eligible invoices for a given student account.
     *
     * @return array<string, mixed>
     */
    public function getStudentOpenInvoices(int $studentProfileId): array
    {
        $student = StudentProfile::withTrashed()
            ->with('studentAccount:id,student_profile_id,account_number,balance,total_billed,total_paid,credit_balance,currency,status')
            ->find($studentProfileId);

        if (! $student || $student->trashed()) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Student profile was not found or has been deactivated.',
            ]);
        }

        $invoices = Invoice::query()
            ->with(['academicYear:id,name', 'semester:id,name'])
            ->where('student_profile_id', $student->id)
            ->whereIn('status', InvoiceStatus::openDbValues())
            ->whereRaw('amount > amount_paid')
            ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('due_date')
            ->orderBy('id')
            ->get()
            ->map(function (Invoice $inv) {
                $amt = Money::fromDecimalString($inv->amount ?? '0.00');
                $paid = Money::fromDecimalString($inv->amount_paid ?? '0.00');
                $bal = Money::maxZero(Money::sub($amt, $paid));

                return [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT),
                    'description' => $inv->description,
                    'issue_date' => $inv->issue_date?->format('Y-m-d'),
                    'due_date' => $inv->due_date?->format('Y-m-d'),
                    'amount' => Money::toFloat($amt),
                    'amount_paid' => Money::toFloat($paid),
                    'balance' => Money::toFloat($bal),
                    'currency' => $inv->currency ?: $this->defaultCurrency(),
                    'status' => $inv->canonicalStatus()->value,
                    'status_label' => $inv->canonicalStatus()->label(),
                    'is_overdue' => $inv->isCurrentlyOverdue(),
                    'academic_year_name' => $inv->academic_year_name_snapshot ?: $inv->academicYear?->name,
                    'semester_name' => $inv->semester_name_snapshot ?: $inv->semester?->name,
                ];
            })
            ->filter(fn (array $row) => $row['balance'] > 0)
            ->values()
            ->all();

        return [
            'student_profile_id' => $student->id,
            'account' => $student->studentAccount ? [
                'id' => $student->studentAccount->id,
                'account_number' => $student->studentAccount->account_number,
                'balance' => round((float) $student->studentAccount->balance, 2),
                'currency' => $student->studentAccount->currency ?: $this->defaultCurrency(),
                'status' => $student->studentAccount->status instanceof \BackedEnum
                    ? $student->studentAccount->status->value
                    : (string) $student->studentAccount->status,
            ] : null,
            'invoices' => $invoices,
        ];
    }

    /**
     * Atomically record a manual student payment and optionally allocate it to 1 or multiple eligible invoices.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordPayment(array $data, ?User $actor = null, bool $legacyCompatMode = false): Payment
    {
        try {
            return DB::transaction(function () use ($data, $actor, $legacyCompatMode) {
                $idempotencyKey = isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                    ? trim((string) $data['idempotency_key'])
                    : null;

                if ($idempotencyKey !== null && Payment::where('idempotency_key', $idempotencyKey)->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'idempotency_key' => 'This payment submission has already been processed.',
                    ]);
                }

                $student = StudentProfile::whereNull('deleted_at')
                    ->whereKey((int) ($data['student_profile_id'] ?? 0))
                    ->lockForUpdate()
                    ->first();

                if (! $student) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Invalid or deleted student profile selected.',
                    ]);
                }

                $account = StudentAccount::whereNull('deleted_at')
                    ->where('student_profile_id', $student->id)
                    ->lockForUpdate()
                    ->first();

                if (! $account) {
                    if ($legacyCompatMode) {
                        $account = $this->accountService->ensureAccountForStudent($student->id, $actor);
                    } else {
                        throw ValidationException::withMessages([
                            'student_account_id' => 'Student does not have an active provisioned financial account.',
                        ]);
                    }
                }

                $acctStatus = $account->status instanceof StudentAccountStatus
                    ? $account->status
                    : StudentAccountStatus::tryFrom((string) $account->status);

                if ($acctStatus === StudentAccountStatus::CLOSED) {
                    throw ValidationException::withMessages([
                        'student_account_id' => 'Cannot record payments against a closed student financial account.',
                    ]);
                }

                $amountStr = Money::fromDecimalString($data['amount'] ?? '0.00');
                if (! Money::isPositive($amountStr)) {
                    throw ValidationException::withMessages([
                        'amount' => 'Payment amount must be greater than zero.',
                    ]);
                }

                $accountCurrency = strtoupper(trim((string) ($account->currency ?: $this->defaultCurrency())));
                $reqCurrency = strtoupper(trim((string) ($data['currency'] ?? $accountCurrency)));
                if ($reqCurrency !== $accountCurrency) {
                    throw ValidationException::withMessages([
                        'currency' => "Payment currency ({$reqCurrency}) must match student account currency ({$accountCurrency}).",
                    ]);
                }

                $methodStr = strtolower(trim((string) ($data['payment_method'] ?? PaymentMethod::CASH->value)));
                $methodEnum = PaymentMethod::tryFrom($methodStr);
                if (! $methodEnum) {
                    throw ValidationException::withMessages([
                        'payment_method' => 'Unsupported payment method specified.',
                    ]);
                }

                $externalRef = isset($data['external_reference']) && trim((string) $data['external_reference']) !== ''
                    ? trim((string) $data['external_reference'])
                    : null;
                $providedRef = isset($data['reference_number']) && trim((string) $data['reference_number']) !== ''
                    ? trim((string) $data['reference_number'])
                    : null;

                if ($externalRef === null && $providedRef !== null && $methodEnum !== PaymentMethod::CASH) {
                    $externalRef = $providedRef;
                }

                if ($methodEnum->requiresExternalReference() && $externalRef === null && $providedRef === null) {
                    throw ValidationException::withMessages([
                        'external_reference' => "An external transaction/slip reference number is required for {$methodEnum->label()} payments.",
                    ]);
                }

                if ($externalRef !== null) {
                    $dupExternal = Payment::withTrashed()
                        ->where(function ($q) use ($externalRef) {
                            $q->where('external_reference', $externalRef)
                                ->orWhere('reference_number', $externalRef);
                        })
                        ->lockForUpdate()
                        ->exists();

                    if ($dupExternal) {
                        throw ValidationException::withMessages([
                            'external_reference' => "Transaction reference '{$externalRef}' has already been recorded.",
                        ]);
                    }
                }

                $referenceNumber = $providedRef ?: $externalRef;
                if ($referenceNumber !== null) {
                    $dupRef = Payment::withTrashed()
                        ->where('reference_number', $referenceNumber)
                        ->lockForUpdate()
                        ->exists();
                    if ($dupRef) {
                        throw ValidationException::withMessages([
                            'reference_number' => "Payment reference '{$referenceNumber}' already exists.",
                        ]);
                    }
                } else {
                    $referenceNumber = $this->generateUniqueInternalRef();
                }

                $receiptNumber = isset($data['receipt_number']) && trim((string) $data['receipt_number']) !== ''
                    ? trim((string) $data['receipt_number'])
                    : null;

                if ($receiptNumber !== null) {
                    if (Payment::withTrashed()->where('receipt_number', $receiptNumber)->lockForUpdate()->exists()) {
                        throw ValidationException::withMessages([
                            'receipt_number' => "Receipt number '{$receiptNumber}' already exists.",
                        ]);
                    }
                } else {
                    $receiptNumber = $this->generateUniqueReceiptNumber();
                }

                $paymentDate = ! empty($data['payment_date'])
                    ? Carbon::parse((string) $data['payment_date'])
                    : now();

                $statusStr = strtolower(trim((string) ($data['status'] ?? PaymentStatus::COMPLETED->value)));
                $statusEnum = PaymentStatus::tryFrom($statusStr);
                if (! $statusEnum) {
                    throw ValidationException::withMessages([
                        'status' => 'Invalid payment status supplied.',
                    ]);
                }

                $allocationsInput = $this->normalizeAllocationInput($data, $amountStr);

                if (! $statusEnum->isAllocatable() && ! empty($allocationsInput)) {
                    throw ValidationException::withMessages([
                        'allocations' => 'Only confirmed (completed) payments may be allocated to invoices.',
                    ]);
                }

                $primaryInvoiceId = count($allocationsInput) === 1
                    ? (int) $allocationsInput[0]['invoice_id']
                    : (! empty($data['invoice_id']) && empty($allocationsInput) ? (int) $data['invoice_id'] : null);

                $remarks = isset($data['remarks']) && trim((string) $data['remarks']) !== ''
                    ? trim((string) $data['remarks'])
                    : null;
                $description = isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : ($remarks ?: "Manual Fee Payment ({$methodEnum->label()})");

                $payment = Payment::create([
                    'receipt_number' => $receiptNumber,
                    'student_account_id' => $account->id,
                    'student_profile_id' => $student->id,
                    'invoice_id' => $primaryInvoiceId,
                    'amount' => $amountStr,
                    'currency' => $accountCurrency,
                    'allocated_amount' => '0.00',
                    'unallocated_amount' => $statusEnum->isConfirmed() ? $amountStr : '0.00',
                    'payment_method' => $methodEnum->value,
                    'reference_number' => $referenceNumber,
                    'external_reference' => $externalRef,
                    'idempotency_key' => $idempotencyKey,
                    'payment_date' => $paymentDate,
                    'recorded_at' => now(),
                    'status' => $statusEnum->value,
                    'verification_status' => 'manual_entry',
                    'description' => $description,
                    'processed_by' => $actor?->id,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                    'remarks' => $remarks,
                    'student_name_snapshot' => trim($student->first_name.' '.$student->last_name),
                    'admission_number_snapshot' => $student->admission_number,
                ]);

                if ($statusEnum->isAllocatable()) {
                    if (! empty($allocationsInput)) {
                        $this->applyAllocationsInternal($payment, $allocationsInput, $actor, $legacyCompatMode);
                    }

                    $this->ledgerService->recalculateAccount($student->id);

                    $payment->refresh();
                    $this->auditService->log(
                        'payment_recorded',
                        $payment,
                        [],
                        [
                            'receipt_number' => $payment->receipt_number,
                            'student_profile_id' => $student->id,
                            'amount' => $payment->amount,
                            'allocated_amount' => $payment->allocated_amount,
                            'unallocated_amount' => $payment->unallocated_amount,
                            'payment_method' => $payment->payment_method,
                            'reference_number' => $payment->reference_number,
                            'external_reference' => $payment->external_reference,
                        ],
                        "Recorded {$payment->currency} {$payment->amount} payment ({$payment->receipt_number}) for {$payment->admission_number_snapshot}"
                    );

                    $this->notifyPaymentConfirmed($payment, $actor, $legacyCompatMode);
                }

                return $this->loadFullRelations($payment);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'reference_number' => 'Duplicate payment detected (unique receipt, reference, or idempotency constraint conflict).',
            ]);
        }
    }

    /**
     * Allocate remaining unallocated funds of an existing confirmed payment across one or more invoices.
     *
     * @param  array<int, array<string, mixed>>  $allocations
     */
    public function allocatePayment(Payment $payment, array $allocations, User $actor): Payment
    {
        if (empty($allocations)) {
            throw ValidationException::withMessages([
                'allocations' => 'Provide at least one invoice allocation entry.',
            ]);
        }

        try {
            return DB::transaction(function () use ($payment, $allocations, $actor) {
                $lockedPayment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

                if ($lockedPayment->status !== PaymentStatus::COMPLETED->value) {
                    throw ValidationException::withMessages([
                        'status' => 'Only confirmed payments may be allocated to invoices.',
                    ]);
                }

                $this->applyAllocationsInternal($lockedPayment, $allocations, $actor, false);
                $this->ledgerService->recalculateAccount($lockedPayment->student_profile_id);

                $lockedPayment->refresh();

                $this->auditService->log(
                    'payment_allocated',
                    $lockedPayment,
                    [],
                    [
                        'receipt_number' => $lockedPayment->receipt_number,
                        'allocated_amount' => $lockedPayment->allocated_amount,
                        'unallocated_amount' => $lockedPayment->unallocated_amount,
                        'allocations_added' => count($allocations),
                    ],
                    "Allocated funds from payment {$lockedPayment->receipt_number}; total allocated {$lockedPayment->currency} {$lockedPayment->allocated_amount}"
                );

                return $this->loadFullRelations($lockedPayment);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'allocations' => 'Duplicate invoice allocation prevented for this payment.',
            ]);
        }
    }

    /**
     * Authoritative idempotent posting of a provider-verified or statement-reconciled payment (Stage 6.5).
     * Never trusts unverified callers directly; called only after provider verification or finance reconciliation.
     *
     * @param  array<string, mixed>  $data
     */
    public function recordVerifiedProviderPayment(array $data, ?User $actor = null): Payment
    {
        return DB::transaction(function () use ($data, $actor) {
            $studentId = (int) ($data['student_profile_id'] ?? 0);
            $externalRef = isset($data['external_reference']) && trim((string) $data['external_reference']) !== ''
                ? trim((string) $data['external_reference'])
                : null;
            $idempotencyKey = isset($data['idempotency_key']) && trim((string) $data['idempotency_key']) !== ''
                ? trim((string) $data['idempotency_key'])
                : null;

            // Idempotent lookup by idempotency key or external provider transaction reference
            if ($idempotencyKey !== null || $externalRef !== null) {
                $existingQuery = Payment::withTrashed()->lockForUpdate();
                $existingQuery->where(function ($q) use ($idempotencyKey, $externalRef) {
                    if ($idempotencyKey !== null) {
                        $q->orWhere('idempotency_key', $idempotencyKey);
                    }
                    if ($externalRef !== null) {
                        $q->orWhere('external_reference', $externalRef)
                            ->orWhere('reference_number', $externalRef);
                    }
                });

                $existing = $existingQuery->first();
                if ($existing) {
                    if ((int) $existing->student_profile_id !== $studentId) {
                        throw ValidationException::withMessages([
                            'external_reference' => "Transaction reference '{$externalRef}' already belongs to another student account.",
                        ]);
                    }
                    if (! $existing->trashed() && $existing->status === PaymentStatus::COMPLETED->value) {
                        return $this->loadFullRelations($existing);
                    }
                    throw ValidationException::withMessages([
                        'external_reference' => "Transaction reference '{$externalRef}' cannot be reused safely.",
                    ]);
                }
            }

            $student = StudentProfile::whereNull('deleted_at')->find($studentId);
            if (! $student) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Invalid or deactivated student profile selected.',
                ]);
            }

            $account = StudentAccount::whereNull('deleted_at')
                ->where('student_profile_id', $student->id)
                ->lockForUpdate()
                ->first();

            if (! $account) {
                $account = $this->accountService->ensureAccountForStudent($student->id, $actor);
            }

            $acctStatus = $account->status instanceof StudentAccountStatus
                ? $account->status
                : StudentAccountStatus::tryFrom((string) $account->status);

            if ($acctStatus === StudentAccountStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'student_account_id' => 'Cannot post external payments to a closed student financial account.',
                ]);
            }

            $amountStr = Money::fromDecimalString($data['amount'] ?? '0.00');
            if (! Money::isPositive($amountStr)) {
                throw ValidationException::withMessages([
                    'amount' => 'Verified payment amount must be greater than zero.',
                ]);
            }

            $accountCurrency = strtoupper(trim((string) ($account->currency ?: $this->defaultCurrency())));
            $reqCurrency = strtoupper(trim((string) ($data['currency'] ?? $accountCurrency)));
            if ($reqCurrency !== $accountCurrency) {
                throw ValidationException::withMessages([
                    'currency' => "Payment currency ({$reqCurrency}) does not match student account currency ({$accountCurrency}).",
                ]);
            }

            $methodStr = strtolower(trim((string) ($data['payment_method'] ?? PaymentMethod::MPESA_STK->value)));
            $methodEnum = PaymentMethod::tryFrom($methodStr);
            if (! $methodEnum) {
                throw ValidationException::withMessages([
                    'payment_method' => 'Unsupported payment method for verified provider posting.',
                ]);
            }

            $verificationStatus = (string) ($data['verification_status'] ?? PaymentVerificationStatus::GATEWAY_VERIFIED->value);
            if (! PaymentVerificationStatus::tryFrom($verificationStatus)) {
                $verificationStatus = PaymentVerificationStatus::GATEWAY_VERIFIED->value;
            }

            $referenceNumber = isset($data['reference_number']) && trim((string) $data['reference_number']) !== ''
                ? trim((string) $data['reference_number'])
                : ($externalRef ?: $this->generateUniqueInternalRef());

            $receiptNumber = $this->generateUniqueReceiptNumber();
            $paymentDate = ! empty($data['payment_date']) ? Carbon::parse((string) $data['payment_date']) : now();

            $allocationsInput = [];
            if (! empty($data['allocations']) && is_array($data['allocations'])) {
                $allocationsInput = $this->normalizeAllocationInput($data, $amountStr);
            } elseif (! empty($data['invoice_id'])) {
                $invId = (int) $data['invoice_id'];
                $targetInv = Invoice::whereKey($invId)->lockForUpdate()->first();
                if ($targetInv && (int) $targetInv->student_profile_id === $student->id && in_array($targetInv->status, InvoiceStatus::openDbValues(), true)) {
                    $room = Money::maxZero(Money::sub(
                        Money::fromDecimalString($targetInv->amount ?? '0.00'),
                        Money::fromDecimalString($targetInv->amount_paid ?? '0.00')
                    ));
                    $applyAmt = Money::min($amountStr, $room);
                    if (Money::isPositive($applyAmt)) {
                        $allocationsInput = [[
                            'invoice_id' => $invId,
                            'amount' => $applyAmt,
                            'notes' => isset($data['allocation_notes']) ? (string) $data['allocation_notes'] : 'Automatic verified payment allocation',
                        ]];
                    }
                }
            }

            $primaryInvoiceId = count($allocationsInput) === 1
                ? (int) $allocationsInput[0]['invoice_id']
                : (! empty($data['invoice_id']) ? (int) $data['invoice_id'] : null);

            $payment = Payment::create([
                'receipt_number' => $receiptNumber,
                'student_account_id' => $account->id,
                'student_profile_id' => $student->id,
                'invoice_id' => $primaryInvoiceId,
                'amount' => $amountStr,
                'currency' => $accountCurrency,
                'allocated_amount' => '0.00',
                'unallocated_amount' => $amountStr,
                'payment_method' => $methodEnum->value,
                'provider' => (string) ($data['provider'] ?? 'mpesa_stk'),
                'reference_number' => $referenceNumber,
                'external_reference' => $externalRef,
                'payer_phone' => isset($data['payer_phone']) ? (string) $data['payer_phone'] : null,
                'payer_name' => isset($data['payer_name']) ? (string) $data['payer_name'] : null,
                'idempotency_key' => $idempotencyKey,
                'payment_date' => $paymentDate,
                'recorded_at' => now(),
                'status' => PaymentStatus::COMPLETED->value,
                'verification_status' => $verificationStatus,
                'verified_at' => $data['verified_at'] ?? now(),
                'verified_by' => $data['verified_by'] ?? $actor?->id,
                'reconciled_at' => $data['reconciled_at'] ?? now(),
                'reconciled_by' => $data['reconciled_by'] ?? $actor?->id,
                'description' => isset($data['description']) && trim((string) $data['description']) !== ''
                    ? trim((string) $data['description'])
                    : "Verified {$methodEnum->label()} Payment",
                'processed_by' => $actor?->id,
                'created_by' => $actor?->id,
                'updated_by' => $actor?->id,
                'remarks' => isset($data['remarks']) ? (string) $data['remarks'] : null,
                'provider_metadata' => is_array($data['provider_metadata'] ?? null) ? $data['provider_metadata'] : null,
                'student_name_snapshot' => trim($student->first_name.' '.$student->last_name),
                'admission_number_snapshot' => $student->admission_number,
            ]);

            if (! empty($allocationsInput)) {
                $this->applyAllocationsInternal($payment, $allocationsInput, $actor, false);
            }

            $this->ledgerService->recalculateAccount($student->id);
            $payment->refresh();

            $this->auditService->log(
                'payment_verified_and_recorded',
                $payment,
                [],
                [
                    'receipt_number' => $payment->receipt_number,
                    'student_profile_id' => $student->id,
                    'provider' => $payment->provider,
                    'verification_status' => $payment->verification_status,
                    'amount' => $payment->amount,
                    'allocated_amount' => $payment->allocated_amount,
                    'unallocated_amount' => $payment->unallocated_amount,
                    'external_reference' => $payment->external_reference,
                ],
                "Verified {$payment->provider} payment {$payment->currency} {$payment->amount} ({$payment->receipt_number}) for {$payment->admission_number_snapshot}"
            );

            $this->notifyPaymentConfirmed($payment, $actor, false);

            return $this->loadFullRelations($payment);
        });
    }

    /**
     * Safely stamp verification & reconciliation metadata onto an existing immutable confirmed payment.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function markExistingPaymentReconciled(Payment $payment, string $verificationStatus, User $actor, array $metadata = []): Payment
    {
        return DB::transaction(function () use ($payment, $verificationStatus, $actor, $metadata) {
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PaymentStatus::COMPLETED->value) {
                throw ValidationException::withMessages([
                    'status' => 'Only confirmed payments may be marked as reconciled.',
                ]);
            }

            $old = [
                'verification_status' => $locked->verification_status,
                'reconciled_at' => $locked->reconciled_at?->toIso8601String(),
            ];

            $mergedMeta = array_merge(is_array($locked->provider_metadata) ? $locked->provider_metadata : [], $metadata);

            $locked->update([
                'verification_status' => $verificationStatus,
                'verified_at' => $locked->verified_at ?? now(),
                'verified_by' => $locked->verified_by ?? $actor->id,
                'reconciled_at' => now(),
                'reconciled_by' => $actor->id,
                'provider_metadata' => $mergedMeta,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'payment_bank_reconciled',
                $locked,
                $old,
                [
                    'verification_status' => $locked->verification_status,
                    'reconciled_by' => $actor->id,
                ],
                "Reconciled existing payment {$locked->receipt_number} ({$locked->external_reference})"
            );

            return $this->loadFullRelations($locked);
        });
    }

    /**
     * Detailed payment record with immutable allocations, student snapshot, and audit history.
     *
     * @return array<string, mixed>
     */
    public function getPaymentDetails(Payment $payment): array
    {
        $loaded = $this->loadFullRelations($payment);
        $openInvoices = $this->getStudentOpenInvoices($loaded->student_profile_id)['invoices'];

        $logs = AuditLog::with('user:id,name,username')
            ->where('auditable_type', Payment::class)
            ->where('auditable_id', $loaded->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'performed_by' => $log->user?->name ?? 'System',
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'payment' => $loaded,
            'open_invoices' => $openInvoices,
            'audit_logs' => $logs,
        ];
    }

    /**
     * Authoritative printable receipt payload for Finance staff or owning Student.
     *
     * @return array<string, mixed>
     */
    public function buildReceiptPayload(Payment $payment): array
    {
        $loaded = $this->loadFullRelations($payment);

        $instituteName = Setting::get('institution_name') ?: 'Emining Training Institute';
        $instituteEmail = Setting::get('institution_email');
        $institutePhone = Setting::get('institution_phone');

        return [
            'institute' => [
                'name' => $instituteName,
                'email' => $instituteEmail,
                'phone' => $institutePhone,
            ],
            'payment' => $loaded,
        ];
    }

    /**
     * Core transactional allocation engine protected with sorted lockForUpdate() queries.
     *
     * @param  array<int, array<string, mixed>>  $rawAllocations
     */
    protected function applyAllocationsInternal(Payment $lockedPayment, array $rawAllocations, ?User $actor, bool $legacyCompatMode): void
    {
        $normalized = [];
        $seenInvoiceIds = [];

        foreach ($rawAllocations as $entry) {
            $invoiceId = (int) ($entry['invoice_id'] ?? 0);
            if ($invoiceId <= 0) {
                throw ValidationException::withMessages([
                    'allocations' => 'Every allocation line must specify a valid invoice.',
                ]);
            }
            if (in_array($invoiceId, $seenInvoiceIds, true)) {
                throw ValidationException::withMessages([
                    'allocations' => 'Duplicate invoice entries are not permitted in the same allocation request.',
                ]);
            }
            $seenInvoiceIds[] = $invoiceId;

            $amtStr = Money::fromDecimalString($entry['amount'] ?? '0.00');
            if (! Money::isPositive($amtStr)) {
                throw ValidationException::withMessages([
                    'allocations' => 'Allocation amount for each invoice must be greater than zero.',
                ]);
            }

            $normalized[] = [
                'invoice_id' => $invoiceId,
                'amount' => $amtStr,
                'notes' => isset($entry['notes']) && trim((string) $entry['notes']) !== '' ? trim((string) $entry['notes']) : null,
            ];
        }

        // Lock existing allocations on this payment to verify remaining funds accurately under concurrency
        $existingPaymentAllocs = PaymentAllocation::where('payment_id', $lockedPayment->id)
            ->lockForUpdate()
            ->get(['id', 'amount']);

        $alreadyAllocatedPayment = '0.00';
        foreach ($existingPaymentAllocs as $existingAlloc) {
            $alreadyAllocatedPayment = Money::add($alreadyAllocatedPayment, $existingAlloc->amount);
        }

        $paymentTotal = Money::fromDecimalString($lockedPayment->amount ?? '0.00');
        $availablePayment = Money::maxZero(Money::sub($paymentTotal, $alreadyAllocatedPayment));

        $requestedTotal = '0.00';
        foreach ($normalized as $item) {
            $requestedTotal = Money::add($requestedTotal, $item['amount']);
        }

        if (Money::compare($requestedTotal, $availablePayment) > 0) {
            throw ValidationException::withMessages([
                'allocations' => "Total allocation ({$lockedPayment->currency} {$requestedTotal}) exceeds available payment balance ({$lockedPayment->currency} {$availablePayment}).",
            ]);
        }

        // Lock target invoices in ascending ID order to avoid deadlocks on concurrent requests
        usort($normalized, static fn (array $a, array $b) => $a['invoice_id'] <=> $b['invoice_id']);

        foreach ($normalized as $line) {
            $invoice = Invoice::whereKey($line['invoice_id'])->lockForUpdate()->first();

            if (! $invoice) {
                throw ValidationException::withMessages([
                    'allocations' => "Invoice #{$line['invoice_id']} was not found.",
                ]);
            }

            if ((int) $invoice->student_profile_id !== (int) $lockedPayment->student_profile_id) {
                throw ValidationException::withMessages([
                    'invoice_id' => "Invoice {$invoice->invoice_number} belongs to a different student account.",
                ]);
            }

            $canonicalStatus = $invoice->canonicalStatus();
            if (! $canonicalStatus->isPayable()) {
                throw ValidationException::withMessages([
                    'invoice_id' => "Invoice {$invoice->invoice_number} is in '{$canonicalStatus->label()}' status and cannot receive allocations.",
                ]);
            }

            if (PaymentAllocation::where('payment_id', $lockedPayment->id)->where('invoice_id', $invoice->id)->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'allocations' => "Payment {$lockedPayment->receipt_number} has already been allocated to invoice {$invoice->invoice_number}.",
                ]);
            }

            $existingInvAllocs = PaymentAllocation::where('invoice_id', $invoice->id)
                ->lockForUpdate()
                ->get(['id', 'amount']);

            $priorPaid = '0.00';
            if ($existingInvAllocs->isNotEmpty()) {
                foreach ($existingInvAllocs as $invAlloc) {
                    $priorPaid = Money::add($priorPaid, $invAlloc->amount);
                }
            } else {
                $priorPaid = Money::fromDecimalString($invoice->amount_paid ?? '0.00');
            }

            $invoiceTotal = Money::fromDecimalString($invoice->amount ?? '0.00');
            $remainingInvoiceBalance = Money::maxZero(Money::sub($invoiceTotal, $priorPaid));

            if (! Money::isPositive($remainingInvoiceBalance)) {
                throw ValidationException::withMessages([
                    'invoice_id' => "Invoice {$invoice->invoice_number} has zero outstanding balance.",
                ]);
            }

            if (Money::compare($line['amount'], $remainingInvoiceBalance) > 0) {
                throw ValidationException::withMessages([
                    'allocations' => "Allocation of {$lockedPayment->currency} {$line['amount']} exceeds remaining balance ({$lockedPayment->currency} {$remainingInvoiceBalance}) on invoice {$invoice->invoice_number}.",
                ]);
            }

            PaymentAllocation::create([
                'payment_id' => $lockedPayment->id,
                'invoice_id' => $invoice->id,
                'student_profile_id' => $lockedPayment->student_profile_id,
                'student_account_id' => $lockedPayment->student_account_id,
                'amount' => $line['amount'],
                'allocated_at' => now(),
                'allocated_by' => $actor?->id,
                'notes' => $line['notes'],
            ]);

            $newPaid = Money::add($priorPaid, $line['amount']);
            $newBalance = Money::maxZero(Money::sub($invoiceTotal, $newPaid));
            $wasLegacyStatus = in_array((string) $invoice->status, ['unpaid', 'partial'], true);

            $nextStatus = Money::compare($newBalance, '0.00') === 0
                ? InvoiceStatus::PAID->value
                : ($legacyCompatMode && $wasLegacyStatus ? 'partial' : InvoiceStatus::PARTIALLY_PAID->value);

            $invoice->update([
                'amount_paid' => $newPaid,
                'balance' => $newBalance,
                'status' => $nextStatus,
                'updated_by' => $actor?->id,
            ]);
        }

        $newPaymentAllocated = Money::add($alreadyAllocatedPayment, $requestedTotal);
        $newPaymentUnallocated = Money::maxZero(Money::sub($paymentTotal, $newPaymentAllocated));

        $lockedPayment->update([
            'allocated_amount' => $newPaymentAllocated,
            'unallocated_amount' => $newPaymentUnallocated,
            'updated_by' => $actor?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<int, array{invoice_id: int, amount: string, notes: ?string}>
     */
    protected function normalizeAllocationInput(array $data, string $paymentAmount): array
    {
        if (! empty($data['allocations']) && is_array($data['allocations'])) {
            return array_values(array_map(static fn (array $row) => [
                'invoice_id' => (int) ($row['invoice_id'] ?? 0),
                'amount' => Money::fromDecimalString($row['amount'] ?? '0.00'),
                'notes' => isset($row['notes']) ? (string) $row['notes'] : null,
            ], $data['allocations']));
        }

        if (! empty($data['invoice_id'])) {
            return [[
                'invoice_id' => (int) $data['invoice_id'],
                'amount' => $paymentAmount,
                'notes' => null,
            ]];
        }

        return [];
    }

    protected function generateUniqueReceiptNumber(): string
    {
        $year = date('Y');
        $prefix = "RCP-{$year}-";
        $seq = 0;

        $existing = Payment::withTrashed()
            ->where('receipt_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('receipt_number');

        foreach ($existing as $num) {
            $parts = explode('-', (string) $num);
            if (count($parts) === 3 && ctype_digit($parts[2])) {
                $seq = max($seq, (int) $parts[2]);
            }
        }

        do {
            $seq++;
            $candidate = sprintf('%s%06d', $prefix, $seq);
        } while (Payment::withTrashed()->where('receipt_number', $candidate)->exists());

        return $candidate;
    }

    protected function generateUniqueInternalRef(): string
    {
        $year = date('Y');
        $prefix = "PAY-{$year}-";
        $seq = 0;

        $existing = Payment::withTrashed()
            ->where('reference_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('reference_number');

        foreach ($existing as $num) {
            $parts = explode('-', (string) $num);
            if (count($parts) === 3 && ctype_digit($parts[2])) {
                $seq = max($seq, (int) $parts[2]);
            }
        }

        do {
            $seq++;
            $candidate = sprintf('%s%06d', $prefix, $seq);
        } while (Payment::withTrashed()->where('reference_number', $candidate)->exists());

        return $candidate;
    }

    protected function notifyPaymentConfirmed(Payment $payment, ?User $actor, bool $legacyCompatMode = false): void
    {
        $payment->loadMissing('student.user');
        $formattedAmount = number_format((float) $payment->amount, 2);
        $dispatcher = app(NotificationDispatchService::class);
        $studentUrl = $legacyCompatMode ? '/my-fees' : '/my-payments/'.$payment->id;
        $financeUrl = $legacyCompatMode ? '/finance' : '/finance/payments/'.$payment->id;

        if ($payment->student?->user) {
            $dispatcher->notifyUser(
                $payment->student->user,
                'Fee Payment Confirmed',
                "Your payment of {$payment->currency} {$formattedAmount} (Receipt: {$payment->receipt_number}) has been confirmed.",
                'finance',
                $studentUrl,
                'success',
                ['payment_id' => $payment->id]
            );
        }

        $dispatcher->notifyRoles(
            ['finance_officer'],
            'Student Payment Recorded',
            "Payment of {$payment->currency} {$formattedAmount} ({$payment->receipt_number}) recorded for {$payment->admission_number_snapshot}.",
            'finance',
            $financeUrl,
            'info',
            ['payment_id' => $payment->id],
            $actor?->id
        );
    }

    public function loadFullRelations(Payment $payment): Payment
    {
        return $payment->fresh([
            'student:id,user_id,admission_number,first_name,last_name,program_id,status,deleted_at',
            'student.program:id,code,name,level',
            'studentAccount:id,student_profile_id,account_number,balance,total_billed,total_paid,credit_balance,currency,status',
            'invoice:id,invoice_number,description,amount,amount_paid,balance,status',
            'allocations' => fn ($q) => $q->with([
                'invoice:id,invoice_number,description,amount,amount_paid,balance,status,issue_date,due_date',
                'allocator:id,name,username',
            ])->orderBy('id'),
            'processor:id,name,username',
            'creator:id,name,username',
        ]);
    }

    protected function defaultCurrency(): string
    {
        return (string) (Setting::get('currency') ?: 'KES');
    }
}
