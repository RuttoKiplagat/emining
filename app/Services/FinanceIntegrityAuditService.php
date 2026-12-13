<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentStatus;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\StudentAccount;
use App\Models\StudentProfile;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

class FinanceIntegrityAuditService
{
    public function __construct(private StudentLedgerService $ledgerService) {}

    /**
     * Strictly read-only diagnostic check across all persisted finance tables.
     * Never modifies, deletes, or silently repairs database rows.
     *
     * @return array<string, mixed>
     */
    public function runAudit(): array
    {
        $checks = [];

        // 1. Duplicate invoice numbers
        $dupInvoices = DB::table('invoices')
            ->whereNotNull('invoice_number')
            ->whereNull('deleted_at')
            ->select('invoice_number', DB::raw('COUNT(*) as cnt'))
            ->groupBy('invoice_number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('invoice_number')
            ->all();
        $checks[] = $this->makeCheck(
            'duplicate_invoice_numbers',
            'Unique Invoice Numbers',
            'critical',
            count($dupInvoices),
            'Every active invoice carries a unique sequential invoice number.',
            'Duplicate invoice numbers detected in active records.',
            $dupInvoices,
            'Inspect duplicate invoice_number rows in invoices table and consolidate or void errant drafts.'
        );

        // 2. Duplicate receipt numbers & external references
        $dupReceipts = DB::table('payments')
            ->whereNotNull('receipt_number')
            ->whereNull('deleted_at')
            ->select('receipt_number', DB::raw('COUNT(*) as cnt'))
            ->groupBy('receipt_number')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('receipt_number')
            ->all();
        $dupExtRefs = DB::table('payments')
            ->whereNotNull('external_reference')
            ->where('external_reference', '!=', '')
            ->whereNull('deleted_at')
            ->select('external_reference', DB::raw('COUNT(*) as cnt'))
            ->groupBy('external_reference')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('external_reference')
            ->all();
        $dupPayTotal = count($dupReceipts) + count($dupExtRefs);
        $checks[] = $this->makeCheck(
            'duplicate_payment_references',
            'Unique Receipt & External References',
            'critical',
            $dupPayTotal,
            'All payment receipt numbers and external bank/M-Pesa references are unique.',
            'Duplicate receipt numbers or external references detected on payments.',
            array_slice(array_merge($dupReceipts, $dupExtRefs), 0, 10),
            'Audit overlapping payments manually and resolve confirmed duplicate transaction entries.'
        );

        // 3. Duplicate payment allocations (payment_id, invoice_id)
        $dupAllocs = DB::table('payment_allocations')
            ->select('payment_id', 'invoice_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('payment_id', 'invoice_id')
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->map(fn ($r) => "PMT#{$r->payment_id}-INV#{$r->invoice_id}")
            ->all();
        $checks[] = $this->makeCheck(
            'duplicate_payment_allocations',
            'Unique Payment-to-Invoice Allocations',
            'critical',
            count($dupAllocs),
            'Zero duplicate payment-to-invoice allocation links found.',
            'Multiple allocation records found for the same payment and invoice pair.',
            $dupAllocs,
            'Audit payment_allocations rows against uq_s63_payment_invoice_alloc and verify invoice totals.'
        );

        // 4. Cross-student allocations
        $crossStudent = DB::table('payment_allocations as pa')
            ->join('payments as p', 'pa.payment_id', '=', 'p.id')
            ->join('invoices as i', 'pa.invoice_id', '=', 'i.id')
            ->where(function ($q) {
                $q->whereColumn('pa.student_profile_id', '!=', 'p.student_profile_id')
                    ->orWhereColumn('pa.student_profile_id', '!=', 'i.student_profile_id');
            })
            ->pluck('pa.id')
            ->all();
        $checks[] = $this->makeCheck(
            'cross_student_allocations',
            'Strict Same-Student Allocation Isolation',
            'critical',
            count($crossStudent),
            'Every payment allocation belongs strictly to the matching student payment and invoice.',
            'Cross-student mismatch found in payment_allocations.',
            $crossStudent,
            'Inspect flagged payment_allocations IDs and reconcile mismatched student accounts cleanly.'
        );

        // 5. Orphaned child finance records
        $orphanItems = DB::table('invoice_items as ii')
            ->leftJoin('invoices as i', 'ii.invoice_id', '=', 'i.id')
            ->whereNull('i.id')
            ->count();
        $orphanAllocs = DB::table('payment_allocations as pa')
            ->leftJoin('payments as p', 'pa.payment_id', '=', 'p.id')
            ->leftJoin('invoices as i', 'pa.invoice_id', '=', 'i.id')
            ->where(fn ($q) => $q->whereNull('p.id')->orWhereNull('i.id'))
            ->count();
        $checks[] = $this->makeCheck(
            'orphaned_finance_records',
            'Zero Orphaned Invoice Items & Allocations',
            'critical',
            $orphanItems + $orphanAllocs,
            'All invoice items and payment allocations reference valid parent records.',
            'Orphaned child records found without parent invoice or payment.',
            [],
            'Verify foreign key integrity on MariaDB (ON DELETE RESTRICT) and clean test fixtures.'
        );

        // 6. Over-allocated payments or allocated/unallocated drift
        $allocSumsByPayment = DB::table('payment_allocations')
            ->select('payment_id', DB::raw('SUM(amount) as total_alloc'))
            ->groupBy('payment_id')
            ->pluck('total_alloc', 'payment_id');

        $paymentIntegrityIssues = [];
        Payment::query()
            ->select(['id', 'receipt_number', 'amount', 'allocated_amount', 'unallocated_amount', 'status'])
            ->chunkById(500, function ($rows) use ($allocSumsByPayment, &$paymentIntegrityIssues) {
                foreach ($rows as $pmt) {
                    $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
                    $allocCol = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
                    $unallocCol = Money::fromDecimalString($pmt->unallocated_amount ?? '0.00');

                    if (Money::compare($allocCol, $amt) > 0) {
                        $paymentIntegrityIssues[] = $pmt->receipt_number ?: "PMT#{$pmt->id}";

                        continue;
                    }

                    if ($pmt->status !== PaymentStatus::COMPLETED->value && Money::isPositive($allocCol)) {
                        $paymentIntegrityIssues[] = $pmt->receipt_number ?: "PMT#{$pmt->id}";

                        continue;
                    }

                    if (isset($allocSumsByPayment[$pmt->id])) {
                        $sumAlloc = Money::fromDecimalString((string) $allocSumsByPayment[$pmt->id]);
                        $expectedUnalloc = Money::maxZero(Money::sub($amt, $sumAlloc));
                        if (Money::compare($sumAlloc, $allocCol) !== 0 || Money::compare($expectedUnalloc, $unallocCol) !== 0) {
                            $paymentIntegrityIssues[] = $pmt->receipt_number ?: "PMT#{$pmt->id}";
                        }
                    }
                }
            });
        $checks[] = $this->makeCheck(
            'payment_allocation_consistency',
            'Payment Amount & Allocation Parity',
            'critical',
            count($paymentIntegrityIssues),
            'No over-allocated payments, non-completed allocations, or sum drift found.',
            'One or more payments show allocated/unallocated column mismatch vs payment_allocations.',
            $paymentIntegrityIssues,
            'Review flagged receipt numbers against payment_allocations inside a safe audited transaction.'
        );

        // 7. Invoice status, balance, and draft/cancelled invariant checks
        $invoiceIssues = [];
        $cancelledLocks = DB::table('invoice_fee_locks as ifl')
            ->join('invoices as i', 'ifl.invoice_id', '=', 'i.id')
            ->where('i.status', InvoiceStatus::CANCELLED->value)
            ->count();

        Invoice::query()
            ->select(['id', 'invoice_number', 'status', 'amount', 'amount_paid', 'balance'])
            ->chunkById(500, function ($rows) use (&$invoiceIssues) {
                foreach ($rows as $inv) {
                    $amt = Money::fromDecimalString($inv->amount ?? '0.00');
                    $paid = Money::fromDecimalString($inv->amount_paid ?? '0.00');
                    $bal = Money::fromDecimalString($inv->balance ?? '0.00');
                    $status = (string) $inv->status;

                    if (Money::compare($paid, $amt) > 0) {
                        $invoiceIssues[] = $inv->invoice_number ?: "INV#{$inv->id}";

                        continue;
                    }
                    if ($status === InvoiceStatus::DRAFT->value && Money::isPositive($paid)) {
                        $invoiceIssues[] = $inv->invoice_number ?: "INV#{$inv->id}";

                        continue;
                    }
                    if ($status === InvoiceStatus::CANCELLED->value && (Money::isPositive($paid) || Money::isPositive($bal))) {
                        $invoiceIssues[] = $inv->invoice_number ?: "INV#{$inv->id}";

                        continue;
                    }
                    if ($status === InvoiceStatus::PAID->value && Money::compare(Money::maxZero(Money::sub($amt, $paid)), '0.00') !== 0) {
                        $invoiceIssues[] = $inv->invoice_number ?: "INV#{$inv->id}";
                    }
                }
            });
        $checks[] = $this->makeCheck(
            'invoice_status_balance_invariants',
            'Invoice Balance & Draft/Cancelled Isolation',
            'critical',
            count($invoiceIssues) + $cancelledLocks,
            'Invoice paid totals, balances, drafts, cancelled invoices, and fee locks match invariants.',
            'Invoice balance/status or cancelled fee lock inconsistencies found.',
            $invoiceIssues,
            'Audit flagged invoices and inspect cancellation/allocation audit logs.'
        );

        // 8. Account cached balance vs authoritative StudentLedgerService drift + missing accounts
        $missingAccounts = StudentProfile::query()->whereDoesntHave('studentAccount')->count();
        $driftedAccounts = [];

        // Pre-aggregate invoice & payment totals in 2 batch SQL queries so synced accounts skip per-row ledger hydration
        $billedByStudent = DB::table('invoices')
            ->whereNull('deleted_at')
            ->whereNotIn('status', [InvoiceStatus::DRAFT->value, InvoiceStatus::CANCELLED->value])
            ->selectRaw('student_profile_id, COALESCE(SUM(amount), 0) as total_billed')
            ->groupBy('student_profile_id')
            ->pluck('total_billed', 'student_profile_id')
            ->all();

        $paidByStudent = DB::table('payments')
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->selectRaw('student_profile_id, COALESCE(SUM(amount), 0) as total_paid')
            ->groupBy('student_profile_id')
            ->pluck('total_paid', 'student_profile_id')
            ->all();

        StudentAccount::query()
            ->whereNull('deleted_at')
            ->with(['student' => fn ($q) => $q->withTrashed()->select(['id', 'admission_number', 'deleted_at'])])
            ->chunkById(100, function ($accounts) use (&$driftedAccounts, $billedByStudent, $paidByStudent) {
                foreach ($accounts as $acct) {
                    if (! $acct->student) {
                        continue;
                    }
                    $sid = (int) $acct->student_profile_id;
                    $sqlBilled = Money::fromDecimalString($billedByStudent[$sid] ?? '0.00');
                    $sqlPaid = Money::fromDecimalString($paidByStudent[$sid] ?? '0.00');
                    $expectedNet = Money::sub($sqlBilled, $sqlPaid);
                    $expectedBal = Money::maxZero($expectedNet);
                    $expectedCredit = Money::compare($expectedNet, '0.00') < 0 ? Money::sub('0.00', $expectedNet) : '0.00';

                    // Fast-path: if cached snapshot matches SQL aggregates identically and no explicit credit edge-case exists, skip heavy hydration
                    $fastMatch = Money::compare($acct->total_billed ?? '0.00', $sqlBilled) === 0
                        && Money::compare($acct->total_paid ?? '0.00', $sqlPaid) === 0
                        && Money::compare($acct->balance ?? '0.00', $expectedBal) === 0
                        && Money::compare($acct->credit_balance ?? '0.00', $expectedCredit) === 0;

                    if ($fastMatch) {
                        continue;
                    }

                    // Confirm suspected drift via authoritative StudentLedgerService (handles partial credit allocations cleanly)
                    $live = $this->ledgerService->calculateStudentBalancesWithPayments(
                        $sid,
                        $acct,
                        null,
                        true
                    )['balances'];
                    if (
                        Money::compare($acct->total_billed ?? '0.00', $live['total_billed_raw']) !== 0
                        || Money::compare($acct->total_paid ?? '0.00', $live['total_paid_raw']) !== 0
                        || Money::compare($acct->balance ?? '0.00', $live['balance_raw']) !== 0
                        || Money::compare($acct->credit_balance ?? '0.00', $live['credit_balance_raw']) !== 0
                    ) {
                        $driftedAccounts[] = $acct->account_number ?: ($acct->student->admission_number ?? "ACCT#{$acct->id}");
                    }
                }
            });

        $checks[] = $this->makeCheck(
            'student_account_ledger_parity',
            'StudentAccount Cache vs Live Ledger Parity',
            'warning',
            $missingAccounts + count($driftedAccounts),
            'Every active student holds an account synchronized 1:1 with StudentLedgerService.',
            'Detected unprovisioned student accounts or cached StudentAccount balance drift vs live ledger.',
            $driftedAccounts,
            'Use Finance Student Account Provision or Recalculate action (audited) to synchronize account snapshots.'
        );

        // 9. Soft-deleted students retaining open receivables/credits
        $archivedWithBalance = StudentAccount::query()
            ->whereHas('student', fn ($q) => $q->onlyTrashed())
            ->where(fn ($q) => $q->where('balance', '>', 0)->orWhere('credit_balance', '>', 0))
            ->pluck('account_number')
            ->all();
        $checks[] = $this->makeCheck(
            'archived_students_open_balances',
            'Archived Students With Open Balances',
            'warning',
            count($archivedWithBalance),
            'Zero soft-deleted student profiles carry unresolved balances or credits.',
            'Archived (soft-deleted) student accounts hold non-zero balances preserved for audit history.',
            $archivedWithBalance,
            'Review archived accounts transparently in Outstanding Balances (Include Archived) with Finance supervision.'
        );

        // 10. Reconciliation invariants (double-claimed payments / invalid settled M-Pesa states)
        $doubleClaimedBank = DB::table('bank_statement_lines')
            ->whereNotNull('matched_payment_id')
            ->where('reconciliation_status', 'reconciled')
            ->select('matched_payment_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('matched_payment_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('matched_payment_id')
            ->all();

        $badMpesaLinks = MpesaTransaction::query()
            ->whereNotNull('payment_id')
            ->where(function ($q) {
                $q->where('status', '!=', 'completed')
                    ->orWhereHas('payment', fn ($pq) => $pq->where('status', '!=', PaymentStatus::COMPLETED->value));
            })
            ->count();

        $checks[] = $this->makeCheck(
            'reconciliation_provider_integrity',
            'M-Pesa & Bank Reconciliation Integrity',
            'critical',
            count($doubleClaimedBank) + $badMpesaLinks,
            'Zero double-claimed bank payments or unverified M-Pesa links to completed payments.',
            'Reconciliation link anomaly detected between provider transactions and payments.',
            $doubleClaimedBank,
            'Inspect bank_statement_lines and mpesa_transactions audit records via Reconciliation Center.'
        );

        $issuesCount = 0;
        $warningsCount = 0;
        $passedCount = 0;
        foreach ($checks as $check) {
            if ($check['status'] === 'pass') {
                $passedCount++;
            } elseif ($check['status'] === 'fail') {
                $issuesCount++;
            } else {
                $warningsCount++;
            }
        }

        return [
            'checked_at' => now()->toIso8601String(),
            'status' => $issuesCount > 0 ? 'attention_required' : ($warningsCount > 0 ? 'warnings_present' : 'healthy'),
            'total_checks' => count($checks),
            'passed_checks' => $passedCount,
            'issues_count' => $issuesCount,
            'warnings_count' => $warningsCount,
            'metrics' => [
                'student_accounts_count' => StudentAccount::count(),
                'active_invoices_count' => Invoice::whereNotIn('status', ['draft', 'cancelled'])->count(),
                'completed_payments_count' => Payment::where('status', PaymentStatus::COMPLETED->value)->count(),
                'payment_allocations_count' => PaymentAllocation::count(),
                'mpesa_transactions_count' => MpesaTransaction::count(),
                'bank_imports_count' => BankStatementImport::count(),
                'bank_lines_count' => BankStatementLine::count(),
            ],
            'checks' => $checks,
        ];
    }

    /**
     * @param  array<int, mixed>  $samples
     * @return array<string, mixed>
     */
    private function makeCheck(
        string $key,
        string $label,
        string $severity,
        int $count,
        string $passMessage,
        string $failMessage,
        array $samples,
        string $remediation
    ): array {
        $status = $count === 0 ? 'pass' : ($severity === 'warning' ? 'warning' : 'fail');

        return [
            'key' => $key,
            'label' => $label,
            'severity' => $severity,
            'status' => $status,
            'count' => $count,
            'message' => $count === 0 ? $passMessage : $failMessage,
            'sample_ids' => array_slice(array_values($samples), 0, 10),
            'remediation' => $remediation,
        ];
    }
}
