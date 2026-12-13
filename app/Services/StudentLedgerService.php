<?php

namespace App\Services;

use App\Enums\FeeType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Enums\StudentAccountStatus;
use App\Http\Resources\StudentAccountResource;
use App\Models\AcademicYear;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\InvoiceFeeLock;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentLedgerService
{
    /**
     * Re-calculates the student's account balance safely based on all active invoices and payments.
     */
    public function recalculateAccount(int $studentId): StudentAccount
    {
        return DB::transaction(function () use ($studentId) {
            $accountService = app(StudentAccountService::class);
            $account = $accountService->ensureAccountForStudent($studentId);
            $locked = StudentAccount::where('id', $account->id)->lockForUpdate()->firstOrFail();

            $totals = $this->calculateStudentBalances($studentId, null, null, forceLive: true);

            $locked->total_billed = $totals['total_billed_raw'];
            $locked->total_paid = $totals['total_paid_raw'];
            $locked->balance = $totals['balance_raw'];
            $locked->credit_balance = $totals['credit_balance_raw'];
            $locked->last_billed_at = $totals['last_billed_at'];
            $locked->last_paid_at = $totals['last_paid_at'];
            $locked->last_recalculated_at = now();
            $locked->save();

            return $locked;
        });
    }

    /**
     * Bill a student for a specific fee structure.
     */
    public function createInvoice(array $data): Invoice
    {
        return DB::transaction(function () use ($data) {
            $student = StudentProfile::where('id', (int) $data['student_profile_id'])
                ->lockForUpdate()
                ->firstOrFail();

            if (! empty($data['fee_structure_id'])) {
                $structure = FeeStructure::where('id', (int) $data['fee_structure_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if (! $structure->is_active) {
                    throw ValidationException::withMessages([
                        'fee_structure_id' => 'Cannot generate an invoice from an inactive fee structure.',
                    ]);
                }

                if ($structure->academic_year_id && ! empty($data['academic_year_id']) && (int) $structure->academic_year_id !== (int) $data['academic_year_id']) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => 'Invoice academic year does not match the selected fee structure academic year.',
                    ]);
                }

                if ($structure->semester_id && ! empty($data['semester_id']) && (int) $structure->semester_id !== (int) $data['semester_id']) {
                    throw ValidationException::withMessages([
                        'semester_id' => 'Invoice semester does not match the selected fee structure semester.',
                    ]);
                }

                if ($structure->program_id) {
                    $hasEnrollmentInProgram = StudentEnrollment::where('student_profile_id', $student->id)
                        ->where('program_id', $structure->program_id)
                        ->where('status', 'active')
                        ->exists();

                    if ((int) $student->program_id !== (int) $structure->program_id && ! $hasEnrollmentInProgram) {
                        throw ValidationException::withMessages([
                            'fee_structure_id' => 'The selected fee structure is scoped to a different academic program than this student.',
                        ]);
                    }
                }
            }

            if (! empty($data['semester_id'])) {
                $semester = Semester::findOrFail((int) $data['semester_id']);
                if (! empty($data['academic_year_id']) && (int) $semester->academic_year_id !== (int) $data['academic_year_id']) {
                    throw ValidationException::withMessages([
                        'semester_id' => 'The selected semester does not belong to the specified academic year.',
                    ]);
                }
            }

            // Check if this exact fee structure was already billed to the student for the given period to prevent duplicate billing
            if (isset($data['fee_structure_id']) && isset($data['semester_id'])) {
                $existing = Invoice::where('student_profile_id', $data['student_profile_id'])
                    ->where('fee_structure_id', $data['fee_structure_id'])
                    ->where('semester_id', $data['semester_id'])
                    ->where('status', '!=', 'cancelled')
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    throw new Exception('Student has already been billed for this fee structure in the given semester.');
                }
            }

            $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id);
            $acctStatus = $account->status instanceof \App\Enums\StudentAccountStatus
                ? $account->status
                : \App\Enums\StudentAccountStatus::tryFrom((string) $account->status);
            if ($acctStatus === \App\Enums\StudentAccountStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Cannot bill a student whose financial account is closed.',
                ]);
            }

            $amountStr = Money::fromDecimalString($data['amount'] ?? '0.00');
            if (! Money::isPositive($amountStr)) {
                throw ValidationException::withMessages([
                    'amount' => 'Invoice amount must be greater than zero.',
                ]);
            }
            $year = date('Y');
            $prefix = "INV-{$year}-";
            $seq = 0;
            foreach (Invoice::withTrashed()->where('invoice_number', 'like', "{$prefix}%")->lockForUpdate()->pluck('invoice_number') as $num) {
                $parts = explode('-', (string) $num);
                if (count($parts) === 3 && ctype_digit($parts[2])) {
                    $seq = max($seq, (int) $parts[2]);
                }
            }
            do {
                $seq++;
                $invoiceNumber = sprintf('%s%06d', $prefix, $seq);
            } while (Invoice::withTrashed()->where('invoice_number', $invoiceNumber)->exists());

            $program = $student->program_id ? Program::find($student->program_id) : null;
            $ay = ! empty($data['academic_year_id']) ? AcademicYear::find((int) $data['academic_year_id']) : null;
            $sem = ! empty($data['semester_id']) ? Semester::find((int) $data['semester_id']) : null;
            $feeStruct = ! empty($data['fee_structure_id']) ? FeeStructure::find((int) $data['fee_structure_id']) : null;

            $payload = array_merge($data, [
                'invoice_number' => $data['invoice_number'] ?? $invoiceNumber,
                'student_account_id' => $data['student_account_id'] ?? $account->id,
                'program_id' => $data['program_id'] ?? $student->program_id,
                'issue_date' => $data['issue_date'] ?? now()->toDateString(),
                'subtotal' => $amountStr,
                'discount_amount' => '0.00',
                'amount' => $amountStr,
                'amount_paid' => '0.00',
                'balance' => $amountStr,
                'currency' => $account->currency ?: 'KES',
                'status' => $data['status'] ?? 'unpaid',
                'student_name_snapshot' => trim($student->first_name.' '.$student->last_name),
                'admission_number_snapshot' => $student->admission_number,
                'program_name_snapshot' => $program ? "{$program->code} — {$program->name}" : null,
                'academic_year_name_snapshot' => $ay?->name,
                'semester_name_snapshot' => $sem?->name,
                'issued_at' => now(),
            ]);

            $invoice = Invoice::create($payload);

            $feeTypeVal = $feeStruct?->type instanceof FeeType
                ? $feeStruct->type->value
                : (string) ($feeStruct?->type ?? 'other');

            $item = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'fee_structure_id' => $feeStruct?->id,
                'academic_year_id' => $ay?->id,
                'semester_id' => $sem?->id,
                'fee_code_snapshot' => $feeStruct?->code,
                'description' => $invoice->description,
                'category' => $feeTypeVal,
                'quantity' => 1,
                'unit_amount' => $amountStr,
                'total_amount' => $amountStr,
            ]);

            if ($feeStruct && $ay) {
                $scopeKey = 'ay:'.$ay->id.':sem:'.($sem?->id ?? 0);
                if (! InvoiceFeeLock::where('student_profile_id', $student->id)->where('fee_structure_id', $feeStruct->id)->where('period_scope_key', $scopeKey)->exists()) {
                    InvoiceFeeLock::create([
                        'student_profile_id' => $student->id,
                        'fee_structure_id' => $feeStruct->id,
                        'academic_year_id' => $ay->id,
                        'period_scope_key' => $scopeKey,
                        'invoice_id' => $invoice->id,
                        'invoice_item_id' => $item->id,
                    ]);
                }
            }

            $this->recalculateAccount($data['student_profile_id']);

            $invoice->loadMissing('student.user');
            $formattedAmount = number_format((float) $invoice->amount, 2);
            app(NotificationDispatchService::class)->notifyUser(
                $invoice->student?->user,
                'New Fee Invoice Posted',
                "An invoice of KES {$formattedAmount} ({$invoice->description}) has been posted to your student account.",
                'finance',
                '/my-fees',
                'info',
                ['invoice_id' => $invoice->id]
            );

            return $invoice;
        });
    }

    /**
     * Record a payment and optionally allocate it to a specific invoice (backward-compatible Phase 8 wrapper).
     */
    public function recordPayment(array $data): Payment
    {
        $actor = null;
        if (! empty($data['processed_by'])) {
            $actor = User::find((int) $data['processed_by']);
        } elseif (auth()->check() && auth()->user() instanceof User) {
            $actor = auth()->user();
        }

        return app(PaymentAllocationService::class)->recordPayment($data, $actor, legacyCompatMode: true);
    }

    /**
     * Single authoritative student financial balance calculation backed by exact bcmath arithmetic.
     *
     * @param  Collection<int, Invoice>|null  $preloadedInvoices
     * @param  Collection<int, Payment>|null  $preloadedPayments
     * @return array<string, mixed>
     */
    public function calculateStudentBalances(
        int $studentProfileId,
        ?StudentAccount $existingAccount = null,
        ?string $asOfDate = null,
        bool $forceLive = false,
        ?Collection $preloadedInvoices = null,
        ?Collection $preloadedPayments = null
    ): array {
        return $this->calculateStudentBalancesWithPayments(
            $studentProfileId,
            $existingAccount,
            $asOfDate,
            $forceLive,
            $preloadedInvoices,
            $preloadedPayments
        )['balances'];
    }

    /**
     * Authoritative balance calculation plus the already-loaded completed payments collection
     * so callers like Student Dashboard avoid duplicate Payment queries.
     *
     * @param  Collection<int, Invoice>|null  $preloadedInvoices
     * @param  Collection<int, Payment>|null  $preloadedPayments
     * @return array{balances: array<string, mixed>, completed_payments: Collection<int, Payment>}
     */
    public function calculateStudentBalancesWithPayments(
        int $studentProfileId,
        ?StudentAccount $existingAccount = null,
        ?string $asOfDate = null,
        bool $forceLive = false,
        ?Collection $preloadedInvoices = null,
        ?Collection $preloadedPayments = null
    ): array {
        $asOf = $this->normalizeDateFilter($asOfDate, 'as_of_date');

        $allInvoices = $preloadedInvoices ?? Invoice::query()
            ->where('student_profile_id', $studentProfileId)
            ->orderBy('id')
            ->get();

        if ($preloadedPayments !== null) {
            $allPayments = $preloadedPayments;
        } else {
            $allPayments = Payment::query()
                ->where('student_profile_id', $studentProfileId)
                ->orderBy('id')
                ->get();

            if ($allPayments->isNotEmpty()) {
                $allPayments->loadMissing([
                    'allocations' => fn ($q) => $q->with('invoice:id,status,amount')->orderBy('id'),
                    'invoice:id,status,amount',
                ]);
            }
        }

        $existingAccount ??= StudentAccount::where('student_profile_id', $studentProfileId)->first();

        $completedAll = $allPayments->filter(fn (Payment $p) => $p->status === PaymentStatus::COMPLETED->value)->values();

        // Preserve direct-seeded StudentAccount figures on read-only paths when zero invoice rows exist
        // while the account holds seeded billed/balance figures (legacy fixtures/tests without Invoice records).
        if (
            ! $forceLive
            && $asOf === null
            && $allInvoices->isEmpty()
            && $existingAccount
            && ($allPayments->isEmpty() || Money::isPositive($existingAccount->total_billed ?? '0.00') || Money::isPositive($existingAccount->balance ?? '0.00'))
        ) {
            $acctBilled = Money::fromDecimalString($existingAccount->total_billed ?? '0.00');
            $acctPaid = Money::fromDecimalString($existingAccount->total_paid ?? '0.00');
            $acctBal = Money::fromDecimalString($existingAccount->balance ?? Money::maxZero(Money::sub($acctBilled, $acctPaid)));
            $acctCredit = Money::fromDecimalString($existingAccount->credit_balance ?? Money::maxZero(Money::sub($acctPaid, $acctBilled)));

            return [
                'balances' => $this->formatBalanceSummaryPayload(
                    totalBilled: $acctBilled,
                    totalPaid: $acctPaid,
                    totalAllocated: Money::min($acctPaid, $acctBilled),
                    unallocatedCredit: '0.00',
                    invoiceOutstanding: $acctBal,
                    balance: $acctBal,
                    creditBalance: $acctCredit,
                    invoicesCount: 0,
                    openInvoicesCount: 0,
                    paymentsCount: 0,
                    unallocatedPaymentsCount: 0,
                    cancelledInvoicesCount: 0,
                    draftInvoicesCount: 0,
                    lastBilledAt: $existingAccount->last_billed_at,
                    lastPaidAt: $existingAccount->last_paid_at,
                    asOfDate: null,
                    currency: $existingAccount->currency ?: $this->defaultCurrency(),
                    accountNumber: $existingAccount->account_number,
                    accountStatus: $existingAccount->status instanceof StudentAccountStatus
                        ? $existingAccount->status->value
                        : (string) ($existingAccount->status ?: 'active')
                ),
                'completed_payments' => $completedAll,
            ];
        }

        $activeInvoices = new Collection;
        $invoicesById = new Collection;
        $cancelledCount = 0;
        $draftCount = 0;
        $totalBilled = '0.00';
        $lastBilledAt = null;

        foreach ($allInvoices as $inv) {
            $invoicesById->put((int) $inv->id, $inv);
            $invDate = $this->effectiveInvoiceDate($inv);

            if ($asOf !== null && $invDate > $asOf) {
                continue;
            }

            if ($inv->status === InvoiceStatus::DRAFT->value) {
                $draftCount++;

                continue;
            }

            if ($inv->status === InvoiceStatus::CANCELLED->value) {
                $cancelledCount++;

                continue;
            }

            $activeInvoices->push($inv);
            $totalBilled = Money::add($totalBilled, Money::fromDecimalString($inv->amount ?? '0.00'));

            $stamp = $inv->issued_at ?? $inv->issue_date ?? $inv->created_at;
            if ($stamp && ($lastBilledAt === null || $stamp > $lastBilledAt)) {
                $lastBilledAt = $stamp;
            }
        }

        $completedPayments = $allPayments->filter(function (Payment $p) use ($asOf) {
            if ($p->status !== PaymentStatus::COMPLETED->value) {
                return false;
            }
            if ($asOf !== null && $this->effectivePaymentDate($p) > $asOf) {
                return false;
            }

            return true;
        })->values();

        $allocatedPerInvoice = [];
        $totalPaid = '0.00';
        $totalAllocated = '0.00';
        $unallocatedCredit = '0.00';
        $unallocatedPaymentsCount = 0;
        $lastPaidAt = null;

        foreach ($completedPayments as $pmt) {
            $pmtAmt = Money::fromDecimalString($pmt->amount ?? '0.00');
            $totalPaid = Money::add($totalPaid, $pmtAmt);

            if ($pmt->payment_date && ($lastPaidAt === null || $pmt->payment_date > $lastPaidAt)) {
                $lastPaidAt = $pmt->payment_date;
            }

            $resolved = $this->resolvePaymentAllocationBreakdown($pmt, $invoicesById, $allocatedPerInvoice, $asOf);
            $pmtAllocated = $resolved['allocated'];
            $pmtUnallocated = $resolved['unallocated'];

            foreach ($resolved['per_invoice'] as $invId => $allocAmt) {
                $allocatedPerInvoice[$invId] = Money::add($allocatedPerInvoice[$invId] ?? '0.00', $allocAmt);
            }

            $totalAllocated = Money::add($totalAllocated, $pmtAllocated);
            $unallocatedCredit = Money::add($unallocatedCredit, $pmtUnallocated);
            if (Money::isPositive($pmtUnallocated)) {
                $unallocatedPaymentsCount++;
            }
        }

        $invoiceOutstanding = '0.00';
        $openInvoicesCount = 0;
        foreach ($activeInvoices as $inv) {
            $invAmt = Money::fromDecimalString($inv->amount ?? '0.00');
            $paidOnInv = $allocatedPerInvoice[(int) $inv->id] ?? '0.00';
            if ($asOf === null && Money::compare($paidOnInv, '0.00') === 0 && Money::isPositive($inv->amount_paid ?? '0.00')) {
                $paidOnInv = Money::min($invAmt, Money::fromDecimalString($inv->amount_paid));
            }
            $rem = Money::maxZero(Money::sub($invAmt, $paidOnInv));
            if (Money::isPositive($rem)) {
                $invoiceOutstanding = Money::add($invoiceOutstanding, $rem);
                $openInvoicesCount++;
            }
        }

        $balance = Money::maxZero(Money::sub($totalBilled, $totalPaid));
        $creditBalance = Money::maxZero(Money::sub($totalPaid, $totalBilled));
        $currency = $existingAccount?->currency ?: $this->defaultCurrency();

        return [
            'balances' => $this->formatBalanceSummaryPayload(
                totalBilled: $totalBilled,
                totalPaid: $totalPaid,
                totalAllocated: $totalAllocated,
                unallocatedCredit: $unallocatedCredit,
                invoiceOutstanding: $invoiceOutstanding,
                balance: $balance,
                creditBalance: $creditBalance,
                invoicesCount: $activeInvoices->count(),
                openInvoicesCount: $openInvoicesCount,
                paymentsCount: $completedPayments->count(),
                unallocatedPaymentsCount: $unallocatedPaymentsCount,
                cancelledInvoicesCount: $cancelledCount,
                draftInvoicesCount: $draftCount,
                lastBilledAt: $lastBilledAt,
                lastPaidAt: $lastPaidAt,
                asOfDate: $asOf,
                currency: $currency,
                accountNumber: $existingAccount?->account_number,
                accountStatus: $existingAccount?->status instanceof StudentAccountStatus
                    ? $existingAccount->status->value
                    : (string) ($existingAccount?->status ?: 'active')
            ),
            'completed_payments' => $completedPayments,
        ];
    }

    /**
     * Authoritative chronological financial ledger, period balances, open invoices, and unallocated credits.
     *
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function getStudentLedger(int $studentProfileId, array $filters = [], bool $isStaffViewer = false, array $context = []): array
    {
        $student = $context['student'] ?? null;
        if (! $student instanceof StudentProfile) {
            $student = StudentProfile::when($isStaffViewer, fn ($q) => $q->withTrashed())->with([
                'program:id,code,name,level',
                'intake:id,name',
            ])->findOrFail($studentProfileId);
        }

        $skipProvision = (bool) ($context['skip_account_provision'] ?? false);
        $account = array_key_exists('account', $context) ? $context['account'] : null;
        if (! $account instanceof StudentAccount && ! $skipProvision) {
            $account = app(StudentAccountService::class)->ensureAccountForStudent($student->id, null);
        }
        $currency = $account?->currency ?: ($context['default_currency'] ?? $this->defaultCurrency());

        $dateFrom = $this->normalizeDateFilter($filters['date_from'] ?? null, 'date_from');
        $dateTo = $this->normalizeDateFilter($filters['date_to'] ?? null, 'date_to');
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw ValidationException::withMessages([
                'date_to' => 'End date must be on or after the start date.',
            ]);
        }

        $entryTypeFilter = strtolower(trim((string) ($filters['entry_type'] ?? 'all')));
        if (! in_array($entryTypeFilter, ['all', 'charge', 'invoice_charge', 'payment'], true)) {
            $entryTypeFilter = 'all';
        }
        $includeCancelled = $isStaffViewer && filter_var($filters['include_cancelled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $searchTerm = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';
        $sortDirection = strtolower(trim((string) ($filters['sort_direction'] ?? 'asc'))) === 'desc' ? 'desc' : 'asc';

        if (isset($context['invoices']) && $context['invoices'] instanceof Collection) {
            $allInvoices = $context['invoices'];
        } else {
            $allInvoices = Invoice::query()
                ->where('student_profile_id', $student->id)
                ->orderBy('id')
                ->get();

            if ($allInvoices->isNotEmpty()) {
                $invRelations = ['academicYear:id,code,name', 'semester:id,code,name'];
                if ($isStaffViewer) {
                    $invRelations = array_merge($invRelations, ['creator:id,name', 'issuer:id,name', 'canceller:id,name']);
                }
                $allInvoices->loadMissing($invRelations);
            }
        }

        $invoices = $allInvoices->filter(fn (Invoice $inv) => $inv->status !== InvoiceStatus::DRAFT->value)->values();

        if (isset($context['payments']) && $context['payments'] instanceof Collection) {
            $allPayments = $context['payments'];
        } else {
            $allPayments = Payment::query()
                ->where('student_profile_id', $student->id)
                ->orderBy('id')
                ->get();

            if ($allPayments->isNotEmpty()) {
                $allocWith = $isStaffViewer
                    ? ['invoice:id,invoice_number,description,status,amount', 'allocator:id,name']
                    : ['invoice:id,invoice_number,description,status,amount'];
                $pmtRelations = [
                    'invoice:id,invoice_number,description,status,amount',
                    'allocations' => fn ($q) => $q->with($allocWith)->orderBy('id'),
                ];
                if ($isStaffViewer) {
                    $pmtRelations = array_merge($pmtRelations, ['processor:id,name', 'creator:id,name']);
                }
                $allPayments->loadMissing($pmtRelations);
            }
        }

        $payments = $allPayments->filter(fn (Payment $p) => $p->status === PaymentStatus::COMPLETED->value)->values();

        $invoicesById = $invoices->keyBy('id');
        $allocatedPerInvoice = [];
        $unallocatedPaymentsList = [];

        $rawEvents = [];

        foreach ($invoices as $inv) {
            $isCancelled = $inv->status === InvoiceStatus::CANCELLED->value;
            if ($isCancelled && ! $includeCancelled) {
                continue;
            }

            $txDate = $this->effectiveInvoiceDate($inv);
            $invAmt = Money::fromDecimalString($inv->amount ?? '0.00');
            $effectiveCharge = $isCancelled ? '0.00' : $invAmt;
            $invNum = $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT);
            $canonical = $inv->canonicalStatus();

            $rawEvents[] = [
                'entry_key' => 'INV-'.$inv->id,
                'sort_date' => $txDate,
                'sort_priority' => 1,
                'source_id' => (int) $inv->id,
                'transaction_date' => $txDate,
                'transaction_timestamp' => $inv->issued_at?->toIso8601String()
                    ?? $inv->issue_date?->format('Y-m-d')
                    ?? $inv->created_at?->toIso8601String(),
                'transaction_type' => $isCancelled ? 'invoice_cancelled' : 'invoice_charge',
                'transaction_type_label' => $isCancelled ? 'Cancelled Invoice (Void)' : 'Invoice Charge',
                'reference_number' => $invNum,
                'secondary_reference' => $inv->academic_year_name_snapshot ?: $inv->academicYear?->name,
                'invoice_id' => $inv->id,
                'invoice_number' => $invNum,
                'payment_id' => null,
                'receipt_number' => null,
                'description' => $inv->description ?: 'Student Fee Invoice',
                'payment_method' => null,
                'payment_method_label' => null,
                'charge_amount_str' => $effectiveCharge,
                'credit_amount_str' => '0.00',
                'allocated_amount_str' => '0.00',
                'unallocated_amount_str' => '0.00',
                'invoice_original_amount' => Money::toFloat($invAmt),
                'allocations' => [],
                'currency' => $inv->currency ?: $currency,
                'status' => $canonical->value,
                'status_label' => $canonical->label(),
                'recorded_by' => $isStaffViewer
                    ? ($inv->issuer?->name ?? $inv->creator?->name ?? 'System')
                    : 'Finance Office',
                'is_voided' => $isCancelled,
                'void_reason' => $isCancelled ? $inv->cancellation_reason : null,
            ];
        }

        foreach ($payments as $pmt) {
            $txDate = $this->effectivePaymentDate($pmt);
            $pmtAmt = Money::fromDecimalString($pmt->amount ?? '0.00');
            $receiptNo = $pmt->receipt_number ?: 'RCP-'.str_pad((string) $pmt->id, 6, '0', STR_PAD_LEFT);

            $resolved = $this->resolvePaymentAllocationBreakdown($pmt, $invoicesById, $allocatedPerInvoice, null);
            foreach ($resolved['per_invoice'] as $invId => $allocAmt) {
                $allocatedPerInvoice[$invId] = Money::add($allocatedPerInvoice[$invId] ?? '0.00', $allocAmt);
            }

            if (Money::isPositive($resolved['unallocated'])) {
                $unallocatedPaymentsList[] = [
                    'payment_id' => $pmt->id,
                    'receipt_number' => $receiptNo,
                    'reference_number' => $pmt->external_reference ?: $pmt->reference_number,
                    'payment_date' => $txDate,
                    'payment_method' => $pmt->payment_method,
                    'payment_method_label' => $pmt->methodLabel(),
                    'amount' => Money::toFloat($pmtAmt),
                    'allocated_amount' => Money::toFloat($resolved['allocated']),
                    'unallocated_amount' => Money::toFloat($resolved['unallocated']),
                    'currency' => $pmt->currency ?: $currency,
                ];
            }

            $allocItems = $resolved['items'];
            $allocSummaryText = ! empty($allocItems)
                ? implode(', ', array_map(
                    static fn (array $a) => $a['invoice_number'].' ('.number_format((float) $a['amount'], 2).')',
                    $allocItems
                ))
                : 'Unallocated account credit';

            $rawEvents[] = [
                'entry_key' => 'PMT-'.$pmt->id,
                'sort_date' => $txDate,
                'sort_priority' => 2,
                'source_id' => (int) $pmt->id,
                'transaction_date' => $txDate,
                'transaction_timestamp' => $pmt->recorded_at?->toIso8601String()
                    ?? $pmt->payment_date?->toIso8601String()
                    ?? $pmt->created_at?->toIso8601String(),
                'transaction_type' => 'payment',
                'transaction_type_label' => 'Payment Receipt',
                'reference_number' => $receiptNo,
                'secondary_reference' => $pmt->external_reference ?: $pmt->reference_number,
                'invoice_id' => count($allocItems) === 1 ? $allocItems[0]['invoice_id'] : $pmt->invoice_id,
                'invoice_number' => count($allocItems) === 1 ? $allocItems[0]['invoice_number'] : null,
                'payment_id' => $pmt->id,
                'receipt_number' => $receiptNo,
                'description' => ($pmt->description ?: "Payment ({$pmt->methodLabel()})").' — '.$allocSummaryText,
                'payment_method' => $pmt->payment_method,
                'payment_method_label' => $pmt->methodLabel(),
                'charge_amount_str' => '0.00',
                'credit_amount_str' => $pmtAmt,
                'allocated_amount_str' => $resolved['allocated'],
                'unallocated_amount_str' => $resolved['unallocated'],
                'invoice_original_amount' => null,
                'allocations' => $allocItems,
                'currency' => $pmt->currency ?: $currency,
                'status' => $pmt->status,
                'status_label' => $pmt->statusLabel(),
                'recorded_by' => $isStaffViewer
                    ? ($pmt->processor?->name ?? $pmt->creator?->name ?? 'Finance Desk')
                    : 'Finance Desk',
                'is_voided' => false,
                'void_reason' => null,
            ];
        }

        // Strict deterministic chronological ordering prior to running-balance accumulation.
        usort($rawEvents, static function (array $a, array $b): int {
            $dateCmp = strcmp($a['sort_date'], $b['sort_date']);
            if ($dateCmp !== 0) {
                return $dateCmp;
            }
            $prioCmp = $a['sort_priority'] <=> $b['sort_priority'];
            if ($prioCmp !== 0) {
                return $prioCmp;
            }

            return $a['source_id'] <=> $b['source_id'];
        });

        $running = '0.00';
        $openingBalance = '0.00';
        $openingSet = false;
        $periodCharges = '0.00';
        $periodPayments = '0.00';
        $periodAllocated = '0.00';
        $closingBalance = '0.00';
        $periodEntries = [];

        foreach ($rawEvents as $ev) {
            $txDate = $ev['sort_date'];
            $netDelta = Money::sub($ev['charge_amount_str'], $ev['credit_amount_str']);

            if ($dateFrom !== null && $txDate < $dateFrom) {
                $running = Money::add($running, $netDelta);

                continue;
            }

            if ($dateTo !== null && $txDate > $dateTo) {
                continue;
            }

            if (! $openingSet) {
                $openingBalance = $running;
                $openingSet = true;
            }

            $running = Money::add($running, $netDelta);
            $periodCharges = Money::add($periodCharges, $ev['charge_amount_str']);
            $periodPayments = Money::add($periodPayments, $ev['credit_amount_str']);
            $periodAllocated = Money::add($periodAllocated, $ev['allocated_amount_str']);

            $dir = Money::compare($running, '0.00');
            $absRunning = $dir < 0 ? Money::sub('0.00', $running) : $running;

            $periodEntries[] = [
                'entry_key' => $ev['entry_key'],
                'transaction_date' => $ev['transaction_date'],
                'transaction_timestamp' => $ev['transaction_timestamp'],
                'transaction_type' => $ev['transaction_type'],
                'transaction_type_label' => $ev['transaction_type_label'],
                'reference_number' => $ev['reference_number'],
                'secondary_reference' => $ev['secondary_reference'],
                'invoice_id' => $ev['invoice_id'],
                'invoice_number' => $ev['invoice_number'],
                'payment_id' => $ev['payment_id'],
                'receipt_number' => $ev['receipt_number'],
                'description' => $ev['description'],
                'payment_method' => $ev['payment_method'],
                'payment_method_label' => $ev['payment_method_label'],
                'charge_amount' => Money::toFloat($ev['charge_amount_str']),
                'credit_amount' => Money::toFloat($ev['credit_amount_str']),
                'allocated_amount' => Money::toFloat($ev['allocated_amount_str']),
                'unallocated_amount' => Money::toFloat($ev['unallocated_amount_str']),
                'allocations' => $ev['allocations'],
                'running_balance' => Money::toFloat($running),
                'running_balance_abs' => Money::toFloat($absRunning),
                'running_balance_direction' => $dir > 0 ? 'DR' : ($dir < 0 ? 'CR' : 'SETTLED'),
                'running_balance_label' => $dir > 0 ? 'Owing' : ($dir < 0 ? 'Credit' : 'Settled'),
                'currency' => $ev['currency'],
                'status' => $ev['status'],
                'status_label' => $ev['status_label'],
                'recorded_by' => $ev['recorded_by'],
                'is_voided' => $ev['is_voided'],
                'void_reason' => $ev['void_reason'],
            ];
        }

        if (! $openingSet) {
            $openingBalance = $running;
        }
        $closingBalance = Money::sub(Money::add($openingBalance, $periodCharges), $periodPayments);

        // Apply display filters AFTER period balances and per-row chronological running balances are fixed.
        $filteredEntries = array_values(array_filter($periodEntries, static function (array $row) use ($entryTypeFilter, $searchTerm): bool {
            if ($entryTypeFilter === 'charge' || $entryTypeFilter === 'invoice_charge') {
                if (! in_array($row['transaction_type'], ['invoice_charge', 'invoice_cancelled'], true)) {
                    return false;
                }
            } elseif ($entryTypeFilter === 'payment') {
                if ($row['transaction_type'] !== 'payment') {
                    return false;
                }
            }

            if ($searchTerm !== '') {
                $haystack = strtolower(implode(' ', array_filter([
                    $row['reference_number'] ?? '',
                    $row['secondary_reference'] ?? '',
                    $row['description'] ?? '',
                    $row['invoice_number'] ?? '',
                    $row['receipt_number'] ?? '',
                    $row['recorded_by'] ?? '',
                ])));
                if (! str_contains($haystack, $searchTerm)) {
                    return false;
                }
            }

            return true;
        }));

        if ($sortDirection === 'desc') {
            $filteredEntries = array_reverse($filteredEntries);
        }

        $totalMatched = count($filteredEntries);
        $perPageRaw = $filters['per_page'] ?? 25;
        $showAll = $perPageRaw === 'all' || (int) $perPageRaw <= 0;
        $currentPage = max(1, (int) ($filters['page'] ?? 1));

        if ($showAll) {
            $pagedEntries = $filteredEntries;
            $perPage = max(1, $totalMatched);
            $lastPage = 1;
            $currentPage = 1;
        } else {
            $perPage = max(1, min(100, (int) $perPageRaw));
            $lastPage = max(1, (int) ceil($totalMatched / $perPage));
            $currentPage = min($currentPage, $lastPage);
            $offset = ($currentPage - 1) * $perPage;
            $pagedEntries = array_slice($filteredEntries, $offset, $perPage);
        }

        $openInvoices = [];
        foreach ($invoices as $inv) {
            if ($inv->status === InvoiceStatus::CANCELLED->value) {
                continue;
            }
            $invAmt = Money::fromDecimalString($inv->amount ?? '0.00');
            $paidOnInv = $allocatedPerInvoice[(int) $inv->id] ?? '0.00';
            if (Money::compare($paidOnInv, '0.00') === 0 && Money::isPositive($inv->amount_paid ?? '0.00')) {
                $paidOnInv = Money::min($invAmt, Money::fromDecimalString($inv->amount_paid));
            }
            $rem = Money::maxZero(Money::sub($invAmt, $paidOnInv));
            if (Money::isPositive($rem)) {
                $canonical = $inv->canonicalStatus();
                $openInvoices[] = [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT),
                    'description' => $inv->description,
                    'issue_date' => $this->effectiveInvoiceDate($inv),
                    'due_date' => $inv->due_date?->format('Y-m-d'),
                    'amount' => Money::toFloat($invAmt),
                    'amount_paid' => Money::toFloat($paidOnInv),
                    'balance' => Money::toFloat($rem),
                    'currency' => $inv->currency ?: $currency,
                    'status' => $canonical->value,
                    'status_label' => $canonical->label(),
                    'is_overdue' => $inv->isCurrentlyOverdue(),
                ];
            }
        }

        $balanceSummary = $this->calculateStudentBalances($student->id, $account, null, false, $allInvoices, $allPayments);
        $historicalBalanceSummary = $dateTo !== null
            ? $this->calculateStudentBalances($student->id, $account, $dateTo, false, $allInvoices, $allPayments)
            : $balanceSummary;

        $openingCmp = Money::compare($openingBalance, '0.00');
        $closingCmp = Money::compare($closingBalance, '0.00');

        return [
            'currency' => $currency,
            'account' => $account ? StudentAccountResource::make($account)->resolve() : null,
            'student' => [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim($student->first_name.' '.$student->last_name),
                'program_name' => $student->program ? "{$student->program->code} — {$student->program->name}" : null,
                'intake_name' => $student->intake?->name,
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            ],
            'balance_summary' => $balanceSummary,
            'as_of_summary' => $historicalBalanceSummary,
            'period_summary' => [
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'opening_balance' => Money::toFloat($openingBalance),
                'opening_balance_abs' => Money::toFloat($openingCmp < 0 ? Money::sub('0.00', $openingBalance) : $openingBalance),
                'opening_direction' => $openingCmp > 0 ? 'DR' : ($openingCmp < 0 ? 'CR' : 'SETTLED'),
                'period_charges' => Money::toFloat($periodCharges),
                'period_payments' => Money::toFloat($periodPayments),
                'period_allocated' => Money::toFloat($periodAllocated),
                'closing_balance' => Money::toFloat($closingBalance),
                'closing_balance_abs' => Money::toFloat($closingCmp < 0 ? Money::sub('0.00', $closingBalance) : $closingBalance),
                'closing_direction' => $closingCmp > 0 ? 'DR' : ($closingCmp < 0 ? 'CR' : 'SETTLED'),
                'entries_count' => count($periodEntries),
            ],
            'entries' => $pagedEntries,
            'meta' => [
                'current_page' => $currentPage,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $totalMatched,
            ],
            'open_invoices' => $openInvoices,
            'unallocated_payments' => $unallocatedPaymentsList,
        ];
    }

    /**
     * Full printable financial account statement payload for Finance staff or owning Student.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function buildStudentStatement(int $studentProfileId, array $filters = [], bool $isStaffViewer = false): array
    {
        $ledger = $this->getStudentLedger(
            $studentProfileId,
            array_merge($filters, ['per_page' => 'all']),
            $isStaffViewer
        );

        return array_merge($ledger, [
            'institute' => [
                'name' => Setting::get('institution_name') ?: 'Emining Training Institute',
                'email' => Setting::get('institution_email'),
                'phone' => Setting::get('institution_phone'),
            ],
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param  array<int, string>  $allocatedPerInvoiceSoFar
     * @return array{allocated: string, unallocated: string, per_invoice: array<int, string>, items: array<int, array<string, mixed>>}
     */
    protected function resolvePaymentAllocationBreakdown(
        Payment $payment,
        Collection $invoicesById,
        array $allocatedPerInvoiceSoFar,
        ?string $asOfDate = null
    ): array {
        $pmtAmt = Money::fromDecimalString($payment->amount ?? '0.00');
        $perInvoice = [];
        $items = [];
        $allocated = '0.00';

        if ($payment->relationLoaded('allocations') && $payment->allocations->isNotEmpty()) {
            foreach ($payment->allocations as $alloc) {
                if ($asOfDate !== null && $alloc->allocated_at) {
                    $allocDate = $alloc->allocated_at->format('Y-m-d');
                    if ($allocDate > $asOfDate) {
                        continue;
                    }
                }

                $inv = $alloc->invoice ?: $invoicesById->get((int) $alloc->invoice_id);
                if ($inv && in_array($inv->status, [InvoiceStatus::DRAFT->value, InvoiceStatus::CANCELLED->value], true)) {
                    continue;
                }

                $lineAmt = Money::fromDecimalString($alloc->amount ?? '0.00');
                if (! Money::isPositive($lineAmt)) {
                    continue;
                }

                $invId = (int) $alloc->invoice_id;
                $invNum = $inv?->invoice_number ?: 'INV-'.str_pad((string) $invId, 6, '0', STR_PAD_LEFT);
                $perInvoice[$invId] = Money::add($perInvoice[$invId] ?? '0.00', $lineAmt);
                $allocated = Money::add($allocated, $lineAmt);
                $items[] = [
                    'allocation_id' => $alloc->id,
                    'invoice_id' => $invId,
                    'invoice_number' => $invNum,
                    'invoice_description' => $inv?->description,
                    'amount' => Money::toFloat($lineAmt),
                    'allocated_at' => $alloc->allocated_at?->toIso8601String(),
                    'notes' => $alloc->notes,
                ];
            }

            if (Money::compare($allocated, $pmtAmt) > 0) {
                $allocated = $pmtAmt;
            }
        } elseif ($payment->invoice_id && ($inv = ($invoicesById->get((int) $payment->invoice_id) ?: $payment->invoice)) && ! in_array($inv->status, [InvoiceStatus::DRAFT->value, InvoiceStatus::CANCELLED->value], true)) {
            $invAmt = Money::fromDecimalString($inv->amount ?? '0.00');
            $already = $allocatedPerInvoiceSoFar[(int) $inv->id] ?? '0.00';
            $room = Money::maxZero(Money::sub($invAmt, $already));
            $applied = Money::compare($pmtAmt, $room) > 0 ? $room : $pmtAmt;
            if (Money::isPositive($applied)) {
                $allocated = $applied;
                $perInvoice[(int) $inv->id] = $applied;
                $items[] = [
                    'allocation_id' => null,
                    'invoice_id' => (int) $inv->id,
                    'invoice_number' => $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT),
                    'invoice_description' => $inv->description,
                    'amount' => Money::toFloat($applied),
                    'allocated_at' => $payment->payment_date?->toIso8601String(),
                    'notes' => null,
                ];
            }
        } elseif (Money::isPositive($payment->allocated_amount ?? '0.00')) {
            $allocated = Money::min($pmtAmt, Money::fromDecimalString($payment->allocated_amount));
        }

        $unallocated = Money::maxZero(Money::sub($pmtAmt, $allocated));

        return [
            'allocated' => $allocated,
            'unallocated' => $unallocated,
            'per_invoice' => $perInvoice,
            'items' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatBalanceSummaryPayload(
        string $totalBilled,
        string $totalPaid,
        string $totalAllocated,
        string $unallocatedCredit,
        string $invoiceOutstanding,
        string $balance,
        string $creditBalance,
        int $invoicesCount,
        int $openInvoicesCount,
        int $paymentsCount,
        int $unallocatedPaymentsCount,
        int $cancelledInvoicesCount,
        int $draftInvoicesCount,
        mixed $lastBilledAt,
        mixed $lastPaidAt,
        ?string $asOfDate,
        string $currency,
        ?string $accountNumber,
        string $accountStatus
    ): array {
        $netPos = Money::sub($totalBilled, $totalPaid);
        $paymentProgress = Money::isPositive($totalBilled)
            ? round(min(100.0, max(0.0, (Money::toFloat($totalPaid) / Money::toFloat($totalBilled)) * 100)), 1)
            : 0.0;

        return [
            'currency' => $currency,
            'account_number' => $accountNumber,
            'account_status' => $accountStatus,
            'as_of_date' => $asOfDate,
            'total_billed_raw' => $totalBilled,
            'total_paid_raw' => $totalPaid,
            'total_allocated_raw' => $totalAllocated,
            'unallocated_credit_raw' => $unallocatedCredit,
            'invoice_outstanding_raw' => $invoiceOutstanding,
            'balance_raw' => $balance,
            'credit_balance_raw' => $creditBalance,
            'net_position_raw' => $netPos,
            'total_billed' => Money::toFloat($totalBilled),
            'total_paid' => Money::toFloat($totalPaid),
            'total_allocated' => Money::toFloat($totalAllocated),
            'unallocated_credit' => Money::toFloat($unallocatedCredit),
            'invoice_outstanding_balance' => Money::toFloat($invoiceOutstanding),
            'outstanding_balance' => Money::toFloat($balance),
            'balance' => Money::toFloat($balance),
            'credit_balance' => Money::toFloat($creditBalance),
            'net_position' => Money::toFloat($netPos),
            'payment_progress_percent' => $paymentProgress,
            'invoices_count' => $invoicesCount,
            'open_invoices_count' => $openInvoicesCount,
            'payments_count' => $paymentsCount,
            'unallocated_payments_count' => $unallocatedPaymentsCount,
            'cancelled_invoices_count' => $cancelledInvoicesCount,
            'draft_invoices_count' => $draftInvoicesCount,
            'last_billed_at' => $lastBilledAt,
            'last_paid_at' => $lastPaidAt,
        ];
    }

    protected function effectiveInvoiceDate(Invoice $invoice): string
    {
        return $invoice->issue_date?->format('Y-m-d')
            ?? $invoice->issued_at?->format('Y-m-d')
            ?? $invoice->created_at?->format('Y-m-d')
            ?? now()->toDateString();
    }

    protected function effectivePaymentDate(Payment $payment): string
    {
        return $payment->payment_date?->format('Y-m-d')
            ?? $payment->recorded_at?->format('Y-m-d')
            ?? $payment->created_at?->format('Y-m-d')
            ?? now()->toDateString();
    }

    protected function normalizeDateFilter(?string $value, string $field): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $trimmed) === 1) {
            [$y, $m, $d] = array_map('intval', explode('-', $trimmed));
            if (checkdate($m, $d, $y)) {
                return $trimmed;
            }
        }

        throw ValidationException::withMessages([
            $field => "Invalid date format provided for {$field} (expected YYYY-MM-DD).",
        ]);
    }

    protected function defaultCurrency(): string
    {
        return (string) (Setting::get('currency') ?: 'KES');
    }
}
