<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PaymentStatus;
use App\Enums\StudentAccountStatus;
use App\Models\AuditLog;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Program;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class StudentAccountService
{
    public function __construct(private AuditService $auditService) {}

    /**
     * Provision or retrieve the authoritative StudentAccount for a student profile inside a lock-safe transaction.
     */
    public function ensureAccountForStudent(int $studentProfileId, ?User $actor = null): StudentAccount
    {
        try {
            return DB::transaction(function () use ($studentProfileId, $actor) {
                $student = StudentProfile::withTrashed()->whereKey($studentProfileId)->lockForUpdate()->firstOrFail();

                $existing = StudentAccount::withTrashed()
                    ->where('student_profile_id', $student->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    $dirty = false;
                    if ($existing->trashed()) {
                        $existing->restore();
                        $dirty = true;
                    }
                    if (empty($existing->account_number)) {
                        $existing->account_number = $this->formatAccountNumber($student->id);
                        $dirty = true;
                    }
                    if (empty($existing->currency)) {
                        $existing->currency = $this->defaultCurrency();
                        $dirty = true;
                    }
                    if ($dirty) {
                        $existing->updated_by = $actor?->id ?? $existing->updated_by;
                        $existing->save();
                    }

                    return $existing;
                }

                $totals = $this->computeLiveLedgerTotals($student->id);
                $account = StudentAccount::create([
                    'student_profile_id' => $student->id,
                    'account_number' => $this->formatAccountNumber($student->id),
                    'currency' => $this->defaultCurrency(),
                    'total_billed' => $totals['total_billed'],
                    'total_paid' => $totals['total_paid'],
                    'balance' => $totals['balance'],
                    'credit_balance' => $totals['credit_balance'],
                    'status' => StudentAccountStatus::ACTIVE->value,
                    'last_billed_at' => $totals['last_billed_at'],
                    'last_paid_at' => $totals['last_paid_at'],
                    'last_recalculated_at' => now(),
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ]);

                $this->auditService->log(
                    'student_account_provisioned',
                    $account,
                    null,
                    $account->toArray(),
                    "Provisioned financial account {$account->account_number} for {$student->admission_number}"
                );

                return $account;
            });
        } catch (UniqueConstraintViolationException $e) {
            return StudentAccount::where('student_profile_id', $studentProfileId)->firstOrFail();
        }
    }

    /**
     * Paginated list of student financial accounts with program/balance filtering and KPI stats.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, mixed>, currency: string}
     */
    public function list(array $filters, User $viewer): array
    {
        $query = StudentAccount::query()
            ->whereHas('student')
            ->with([
                'student:id,user_id,admission_number,first_name,last_name,other_names,program_id,intake_id,status',
                'student.user:id,name,username,email,is_active',
                'student.program:id,code,name,level',
                'student.activeEnrollment',
                'student.activeEnrollment.academicYear:id,code,name',
            ])
            ->withCount([
                'invoices as invoices_count' => fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']),
                'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
            ]);

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->whereHas('student', fn ($sq) => $sq->where('program_id', $programId));
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', (string) $filters['status']);
        }

        if (! empty($filters['balance_state']) && $filters['balance_state'] !== 'all') {
            if ($filters['balance_state'] === 'owing') {
                $query->where('balance', '>', 0);
            } elseif ($filters['balance_state'] === 'cleared') {
                $query->where('balance', '<=', 0);
            } elseif ($filters['balance_state'] === 'credit') {
                $query->where('credit_balance', '>', 0);
            }
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->orderByDesc('balance')->orderByDesc('id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $this->getDirectoryStats(),
            'currency' => $this->defaultCurrency(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getDirectoryStats(): array
    {
        $accounts = StudentAccount::query()
            ->whereHas('student')
            ->get(['id', 'status', 'total_billed', 'total_paid', 'balance', 'credit_balance']);

        $totalAccounts = $accounts->count();
        $holdAccounts = 0;
        $accountsWithBalance = 0;
        $clearedAccounts = 0;
        $totalBilled = '0.00';
        $totalPaid = '0.00';
        $totalOutstanding = '0.00';
        $totalCredit = '0.00';

        foreach ($accounts as $acct) {
            $statusVal = $acct->status instanceof StudentAccountStatus ? $acct->status->value : (string) $acct->status;
            if ($statusVal === StudentAccountStatus::HOLD->value) {
                $holdAccounts++;
            }

            $billed = Money::fromDecimalString($acct->total_billed ?? '0.00');
            $paid = Money::fromDecimalString($acct->total_paid ?? '0.00');
            $bal = Money::fromDecimalString($acct->balance ?? '0.00');
            $credit = Money::fromDecimalString($acct->credit_balance ?? '0.00');

            $totalBilled = Money::add($totalBilled, $billed);
            $totalPaid = Money::add($totalPaid, $paid);

            if (Money::isPositive($bal)) {
                $accountsWithBalance++;
                $totalOutstanding = Money::add($totalOutstanding, $bal);
            } else {
                $clearedAccounts++;
            }

            if (Money::isPositive($credit)) {
                $totalCredit = Money::add($totalCredit, $credit);
            }
        }

        $totalUnallocated = '0.00';
        $completedPayments = Payment::query()
            ->where('status', PaymentStatus::COMPLETED->value)
            ->whereHas('student')
            ->withCount('allocations')
            ->get(['id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount']);

        foreach ($completedPayments as $pmt) {
            $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
            $alloc = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
            if ((int) ($pmt->allocations_count ?? 0) === 0 && ! Money::isPositive($alloc) && $pmt->invoice_id === null) {
                $totalUnallocated = Money::add($totalUnallocated, $amt);
            } else {
                $unalloc = Money::isPositive($pmt->unallocated_amount ?? '0.00')
                    ? Money::fromDecimalString($pmt->unallocated_amount)
                    : Money::maxZero(Money::sub($amt, $alloc));
                $totalUnallocated = Money::add($totalUnallocated, $unalloc);
            }
        }

        $unprovisionedStudentsCount = StudentProfile::query()
            ->whereDoesntHave('studentAccount')
            ->count();

        return [
            'total_accounts' => $totalAccounts,
            'hold_accounts' => $holdAccounts,
            'accounts_with_balance' => $accountsWithBalance,
            'cleared_accounts' => $clearedAccounts,
            'unprovisioned_students' => $unprovisionedStudentsCount,
            'total_billed' => Money::toFloat($totalBilled),
            'total_paid' => Money::toFloat($totalPaid),
            'total_outstanding' => Money::toFloat($totalOutstanding),
            'total_credit' => Money::toFloat($totalCredit),
            'total_unallocated' => Money::toFloat($totalUnallocated),
        ];
    }

    /**
     * Load authoritative student financial account details, chronological ledger, and audit logs.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAccountDetails(int $studentProfileId, User $viewer, array $filters = []): array
    {
        $canSeeAudit = $viewer->isSuperAdmin() || $viewer->hasAnyPermission(['finance.view_all', 'finance.manage_accounts', 'finance.manage_invoices', 'audit.view']);

        $student = StudentProfile::when($canSeeAudit, fn ($q) => $q->withTrashed())->with([
            'user:id,name,username,email,is_active',
            'program:id,code,name,level',
            'intake:id,name',
        ])->findOrFail($studentProfileId);

        $account = $this->ensureAccountForStudent($student->id, null);

        $invoicesQuery = Invoice::with([
            'feeStructure:id,code,name,type',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'creator:id,name',
            'issuer:id,name',
            'canceller:id,name',
        ])
            ->withCount('items')
            ->where('student_profile_id', $student->id)
            ->orderByDesc('id');

        if (! $canSeeAudit) {
            $invoicesQuery->where('status', '!=', 'draft');
        }

        $invoices = $invoicesQuery->get();

        $paymentsQuery = Payment::with([
            'invoice:id,description,invoice_number,status,amount',
            'allocations.invoice:id,invoice_number,description,status,amount',
            'allocations.allocator:id,name',
            'processor:id,name,username',
            'creator:id,name',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        if (! $canSeeAudit) {
            $paymentsQuery->where('status', PaymentStatus::COMPLETED->value);
        }

        $payments = $paymentsQuery->get();

        $activeEnrollment = StudentEnrollment::with([
            'program:id,code,name,level',
            'academicYear:id,code,name',
            'semester:id,code,name',
            'classGroup:id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->latest('id')
            ->first();

        $canViewSensitivePii = $viewer->isSuperAdmin() || $viewer->hasPermission('students.view_all');
        $canViewOwnPii = $viewer->studentProfile && (int) $viewer->studentProfile->id === (int) $student->id;

        $studentSummary = [
            'id' => $student->id,
            'admission_number' => $student->admission_number,
            'full_name' => trim($student->first_name.' '.$student->last_name),
            'first_name' => $student->first_name,
            'last_name' => $student->last_name,
            'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            'email' => $student->user?->email,
            'phone' => ($canViewSensitivePii || $canViewOwnPii) ? $student->phone : null,
            'program' => $student->program ? [
                'id' => $student->program->id,
                'code' => $student->program->code,
                'name' => $student->program->name,
                'level' => $student->program->level,
            ] : null,
            'intake' => $student->intake ? [
                'id' => $student->intake->id,
                'name' => $student->intake->name,
            ] : null,
        ];

        $auditLogs = [];
        if ($canSeeAudit) {
            $invoiceIds = $invoices->pluck('id')->all();
            $paymentIds = $payments->pluck('id')->all();
            $auditLogs = AuditLog::with('user:id,name,username')
                ->where(function ($q) use ($account, $invoiceIds, $paymentIds) {
                    $q->where(fn ($sq) => $sq->where('auditable_type', StudentAccount::class)->where('auditable_id', $account->id));
                    if (! empty($invoiceIds)) {
                        $q->orWhere(fn ($sq) => $sq->where('auditable_type', Invoice::class)->whereIn('auditable_id', $invoiceIds));
                    }
                    if (! empty($paymentIds)) {
                        $q->orWhere(fn ($sq) => $sq->where('auditable_type', Payment::class)->whereIn('auditable_id', $paymentIds));
                    }
                })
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
        }

        $ledgerData = app(StudentLedgerService::class)->getStudentLedger(
            $student->id,
            $filters,
            $canSeeAudit,
            [
                'student' => $student,
                'account' => $account,
                'invoices' => $invoices->sortBy('id')->values(),
                'payments' => $payments->sortBy('id')->values(),
                'skip_account_provision' => true,
            ]
        );

        $sanitizedInvoices = $invoices->map(function (Invoice $inv) use ($canSeeAudit) {
            $inv->makeHidden(['adjustment_reason', 'created_by', 'updated_by', 'cancelled_by']);
            if (! $canSeeAudit) {
                $inv->makeHidden(['notes', 'cancellation_reason']);
            }

            return $inv;
        });

        $sanitizedPayments = $payments->map(function (Payment $pmt) use ($canSeeAudit) {
            $pmt->makeHidden(['provider_metadata', 'idempotency_key', 'created_by', 'updated_by']);
            if (! $canSeeAudit) {
                $pmt->makeHidden(['remarks', 'verified_by', 'reconciled_by']);
                $pmt->setRelation('processor', null);
                $pmt->setRelation('creator', null);
            }

            return $pmt;
        });

        return [
            'account' => $account,
            'student' => $studentSummary,
            'active_enrollment' => $activeEnrollment ? [
                'id' => $activeEnrollment->id,
                'status' => $activeEnrollment->status instanceof \BackedEnum ? $activeEnrollment->status->value : (string) $activeEnrollment->status,
                'program' => $activeEnrollment->program ? [
                    'id' => $activeEnrollment->program->id,
                    'code' => $activeEnrollment->program->code,
                    'name' => $activeEnrollment->program->name,
                ] : null,
                'academic_year' => $activeEnrollment->academicYear?->name,
                'semester' => $activeEnrollment->semester?->name,
                'class_group' => $activeEnrollment->classGroup ? [
                    'id' => $activeEnrollment->classGroup->id,
                    'code' => $activeEnrollment->classGroup->code,
                    'name' => $activeEnrollment->classGroup->name,
                ] : null,
            ] : null,
            'balance_summary' => $ledgerData['balance_summary'],
            'period_summary' => $ledgerData['period_summary'],
            'ledger_entries' => $ledgerData['entries'],
            'ledger_meta' => $ledgerData['meta'],
            'open_invoices' => $ledgerData['open_invoices'],
            'unallocated_payments' => $ledgerData['unallocated_payments'],
            'invoices' => $sanitizedInvoices,
            'payments' => $sanitizedPayments,
            'audit_logs' => $auditLogs,
        ];
    }

    public function updateStatus(int $studentProfileId, StudentAccountStatus $status, ?string $remarks, User $actor): StudentAccount
    {
        return DB::transaction(function () use ($studentProfileId, $status, $remarks, $actor) {
            $account = $this->ensureAccountForStudent($studentProfileId, $actor);
            $locked = StudentAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();

            $oldStatus = $locked->status instanceof StudentAccountStatus
                ? $locked->status->value
                : (string) ($locked->status ?: StudentAccountStatus::ACTIVE->value);

            $locked->update([
                'status' => $status->value,
                'remarks' => $remarks !== null && trim($remarks) !== '' ? trim($remarks) : $locked->remarks,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'student_account_status_updated',
                $locked,
                ['status' => $oldStatus],
                ['status' => $status->value, 'remarks' => $locked->remarks],
                "Changed financial account {$locked->account_number} status from {$oldStatus} to {$status->value}"
            );

            return $locked->fresh([
                'student:id,user_id,admission_number,first_name,last_name,program_id,status',
                'student.program:id,code,name,level',
                'creator:id,name,username',
                'updater:id,name,username',
            ]);
        });
    }

    /**
     * Institutional Finance Foundation Overview for /finance landing workspace.
     *
     * @return array<string, mixed>
     */
    public function getFinanceOverview(): array
    {
        $currency = $this->defaultCurrency();
        $accountStats = $this->getDirectoryStats();

        $totalStructures = FeeStructure::count();
        $activeStructures = FeeStructure::where('is_active', true)->count();
        $inactiveStructures = max(0, $totalStructures - $activeStructures);
        $mandatoryStructures = FeeStructure::where('is_active', true)->where('is_mandatory', true)->count();

        $recentStructures = FeeStructure::with([
            'program:id,code,name',
            'academicYear:id,code,name',
            'semester:id,code,name',
        ])
            ->withCount('invoices')
            ->latest('id')
            ->limit(6)
            ->get();

        $recentAccounts = StudentAccount::whereHas('student')
            ->with([
                'student:id,admission_number,first_name,last_name,program_id,status',
                'student.program:id,code,name',
            ])
            ->latest('updated_at')
            ->limit(6)
            ->get();

        $recentAuditLogs = AuditLog::with('user:id,name,username')
            ->whereIn('auditable_type', [
                FeeStructure::class,
                StudentAccount::class,
                Invoice::class,
                Payment::class,
            ])
            ->latest('id')
            ->limit(10)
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
            'currency' => $currency,
            'fee_structures_summary' => [
                'total' => $totalStructures,
                'active' => $activeStructures,
                'inactive' => $inactiveStructures,
                'mandatory' => $mandatoryStructures,
                'by_type' => FeeStructure::select('type', DB::raw('COUNT(*) as total'), DB::raw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count'))
                    ->groupBy('type')
                    ->get(),
            ],
            'accounts_summary' => $accountStats,
            'recent_fee_structures' => $recentStructures,
            'recent_accounts' => $recentAccounts,
            'recent_audit_logs' => $recentAuditLogs,
            'programs' => Program::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name']),
        ];
    }

    /**
     * Authoritative bcmath student balance calculation delegated cleanly to StudentLedgerService.
     *
     * @return array<string, mixed>
     */
    public function computeLiveLedgerTotals(int $studentProfileId): array
    {
        return app(StudentLedgerService::class)->calculateStudentBalances(
            $studentProfileId,
            null,
            null,
            forceLive: true
        );
    }

    protected function formatAccountNumber(int $studentProfileId): string
    {
        return sprintf('FIN-STU-%05d', $studentProfileId);
    }

    protected function defaultCurrency(): string
    {
        return (string) (Setting::get('currency') ?: 'KES');
    }
}
