<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentVerificationStatus;
use App\Enums\StudentAccountStatus;
use App\Http\Resources\InvoiceResource;
use App\Models\AcademicYear;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\ClassGroup;
use App\Models\Invoice;
use App\Models\MpesaTransaction;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinanceReportService
{
    public function __construct(
        private StudentLedgerService $ledgerService,
        private ReconciliationService $reconciliationService,
        private AuditService $auditService
    ) {}

    public function defaultCurrency(): string
    {
        return (string) (Setting::get('currency') ?: 'KES');
    }

    /**
     * Scoped lookups safe for finance_officer without needing academic module view permissions.
     *
     * @return array<string, mixed>
     */
    public function getLookups(): array
    {
        $programs = Program::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'level', 'is_active']);

        $academicYears = AcademicYear::query()
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'is_current', 'is_active']);

        $semesters = Semester::query()
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'is_current', 'is_active']);

        $classes = ClassGroup::query()
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'program_id', 'is_active']);

        $bankImports = BankStatementImport::query()
            ->orderByDesc('id')
            ->limit(40)
            ->get(['id', 'bank_name', 'file_name', 'imported_at']);

        return [
            'currency' => $this->defaultCurrency(),
            'programs' => $programs,
            'academic_years' => $academicYears,
            'semesters' => $semesters,
            'classes' => $classes,
            'payment_methods' => PaymentMethod::filterOptions(),
            'verification_statuses' => array_map(
                static fn (PaymentVerificationStatus $s) => ['value' => $s->value, 'label' => $s->label()],
                PaymentVerificationStatus::cases()
            ),
            'invoice_statuses' => array_map(
                static fn (InvoiceStatus $s) => ['value' => $s->value, 'label' => $s->label()],
                InvoiceStatus::cases()
            ),
            'account_statuses' => array_map(
                static fn (StudentAccountStatus $s) => ['value' => $s->value, 'label' => $s->label()],
                StudentAccountStatus::cases()
            ),
            'bank_imports' => $bankImports->map(fn (BankStatementImport $b) => [
                'id' => $b->id,
                'label' => "{$b->bank_name} — {$b->file_name}",
                'imported_at' => $b->imported_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }

    /**
     * Report 1: Authoritative Fee Collection Report with BCMath totals and breakdowns.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getFeeCollectionReport(array $filters = []): array
    {
        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $ayId = ! empty($filters['academic_year_id']) ? (int) $filters['academic_year_id'] : null;
        $semId = ! empty($filters['semester_id']) ? (int) $filters['semester_id'] : null;
        $programId = ! empty($filters['program_id']) ? (int) $filters['program_id'] : null;
        $methodFilter = ! empty($filters['payment_method']) && $filters['payment_method'] !== 'all'
            ? (string) $filters['payment_method']
            : null;
        $providerFilter = ! empty($filters['provider']) && $filters['provider'] !== 'all'
            ? (string) $filters['provider']
            : null;

        $isPeriodScoped = $ayId !== null || $semId !== null;

        // 1. Invoiced totals (strictly non-draft, non-cancelled)
        $invQuery = Invoice::query()
            ->with(['program:id,code,name', 'student:id,program_id,deleted_at', 'student.program:id,code,name']);

        if ($ayId !== null) {
            $invQuery->where('academic_year_id', $ayId);
        }
        if ($semId !== null) {
            $invQuery->where('semester_id', $semId);
        }
        if ($programId !== null) {
            $invQuery->where(function ($q) use ($programId) {
                $q->where('program_id', $programId)
                    ->orWhereHas('student', fn ($sq) => $sq->withTrashed()->where('program_id', $programId));
            });
        }
        if ($dateFrom !== null) {
            $invQuery->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $invQuery->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '<=', $dateTo);
        }

        $totalInvoiced = '0.00';
        $activeInvoiceCount = 0;
        $draftCount = 0;
        $draftAmount = '0.00';
        $cancelledCount = 0;
        $cancelledAmount = '0.00';
        $programBuckets = [];

        $invQuery->chunkById(500, function ($rows) use (
            &$totalInvoiced,
            &$activeInvoiceCount,
            &$draftCount,
            &$draftAmount,
            &$cancelledCount,
            &$cancelledAmount,
            &$programBuckets
        ) {
            foreach ($rows as $inv) {
                $amt = Money::fromDecimalString($inv->amount ?? '0.00');
                $status = (string) $inv->status;
                if ($status === InvoiceStatus::DRAFT->value) {
                    $draftCount++;
                    $draftAmount = Money::add($draftAmount, $amt);

                    continue;
                }
                if ($status === InvoiceStatus::CANCELLED->value) {
                    $cancelledCount++;
                    $cancelledAmount = Money::add($cancelledAmount, $amt);

                    continue;
                }

                $activeInvoiceCount++;
                $totalInvoiced = Money::add($totalInvoiced, $amt);

                $prog = $inv->program ?: $inv->student?->program;
                $pKey = $prog?->id ?? 0;
                if (! isset($programBuckets[$pKey])) {
                    $programBuckets[$pKey] = [
                        'program_id' => $prog?->id,
                        'program_code' => $prog?->code ?? 'UNASSIGNED',
                        'program_name' => $prog?->name ?? ($inv->program_name_snapshot ?: 'Unassigned Program'),
                        'invoiced' => '0.00',
                        'collected' => '0.00',
                        'invoices_count' => 0,
                    ];
                }
                $programBuckets[$pKey]['invoiced'] = Money::add($programBuckets[$pKey]['invoiced'], $amt);
                $programBuckets[$pKey]['invoices_count']++;
            }
        });

        // 2. Confirmed Payment Totals & Breakdowns
        $byMethod = [];
        $byProvider = [];
        $monthlyBuckets = [];
        $totalCollected = '0.00';
        $totalAllocated = '0.00';
        $totalUnallocated = '0.00';
        $paymentIds = [];

        if (! $isPeriodScoped) {
            $pmtQuery = Payment::query()
                ->where('status', PaymentStatus::COMPLETED->value)
                ->with(['student:id,program_id,deleted_at', 'student.program:id,code,name'])
                ->withCount('allocations');

            if ($programId !== null) {
                $pmtQuery->whereHas('student', fn ($sq) => $sq->withTrashed()->where('program_id', $programId));
            }
            if ($methodFilter !== null) {
                $pmtQuery->where('payment_method', $methodFilter);
            }
            if ($providerFilter !== null) {
                $this->applyProviderFilter($pmtQuery, $providerFilter);
            }
            if ($dateFrom !== null) {
                $pmtQuery->whereDate('payment_date', '>=', $dateFrom);
            }
            if ($dateTo !== null) {
                $pmtQuery->whereDate('payment_date', '<=', $dateTo);
            }

            $pmtQuery->chunkById(500, function ($rows) use (
                &$totalCollected,
                &$totalAllocated,
                &$totalUnallocated,
                &$paymentIds,
                &$byMethod,
                &$byProvider,
                &$programBuckets,
                &$monthlyBuckets
            ) {
                foreach ($rows as $pmt) {
                    $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
                    $alloc = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
                    $hasAlloc = (int) ($pmt->allocations_count ?? 0) > 0;

                    if (! $hasAlloc && ! Money::isPositive($alloc) && $pmt->invoice_id === null && ! Money::isPositive($pmt->unallocated_amount ?? '0.00')) {
                        $unalloc = $amt;
                    } elseif ($pmt->unallocated_amount !== null && (Money::isPositive($pmt->unallocated_amount) || Money::isPositive($alloc) || $pmt->invoice_id !== null)) {
                        $unalloc = Money::fromDecimalString($pmt->unallocated_amount);
                    } else {
                        $unalloc = Money::maxZero(Money::sub($amt, $alloc));
                    }

                    $applied = Money::sub($amt, $unalloc);
                    $totalCollected = Money::add($totalCollected, $amt);
                    $totalAllocated = Money::add($totalAllocated, $applied);
                    $totalUnallocated = Money::add($totalUnallocated, $unalloc);
                    $paymentIds[$pmt->id] = true;

                    $this->accumulatePaymentBuckets($pmt, $amt, $byMethod, $byProvider, $monthlyBuckets);

                    $prog = $pmt->student?->program;
                    $pKey = $prog?->id ?? 0;
                    if (! isset($programBuckets[$pKey])) {
                        $programBuckets[$pKey] = [
                            'program_id' => $prog?->id,
                            'program_code' => $prog?->code ?? 'UNASSIGNED',
                            'program_name' => $prog?->name ?? 'Unassigned Program',
                            'invoiced' => '0.00',
                            'collected' => '0.00',
                            'invoices_count' => 0,
                        ];
                    }
                    $programBuckets[$pKey]['collected'] = Money::add($programBuckets[$pKey]['collected'], $amt);
                }
            });
        } else {
            // Period-scoped: combine PaymentAllocation rows + legacy direct-invoice payments capped at invoice room without double counting
            $allocQuery = DB::table('payment_allocations')
                ->join('payments', 'payment_allocations.payment_id', '=', 'payments.id')
                ->join('invoices', 'payment_allocations.invoice_id', '=', 'invoices.id')
                ->whereNull('payments.deleted_at')
                ->whereNull('invoices.deleted_at')
                ->where('payments.status', PaymentStatus::COMPLETED->value)
                ->whereNotIn('invoices.status', ['draft', 'cancelled']);

            if ($ayId !== null) {
                $allocQuery->where('invoices.academic_year_id', $ayId);
            }
            if ($semId !== null) {
                $allocQuery->where('invoices.semester_id', $semId);
            }
            if ($programId !== null) {
                $allocQuery->where('invoices.program_id', $programId);
            }
            if ($methodFilter !== null) {
                $allocQuery->where('payments.payment_method', $methodFilter);
            }
            if ($providerFilter !== null) {
                $this->applyProviderFilterOnJoinedPayments($allocQuery, $providerFilter);
            }
            if ($dateFrom !== null) {
                $allocQuery->whereDate('payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo !== null) {
                $allocQuery->whereDate('payments.payment_date', '<=', $dateTo);
            }

            $allocRows = $allocQuery->select([
                'payment_allocations.amount as amt',
                'payments.id as payment_id',
                'payments.payment_method',
                'payments.provider',
                'payments.payment_date',
                'invoices.program_id as invoice_program_id',
            ])->get();

            $legacyQuery = Payment::query()
                ->join('invoices', 'payments.invoice_id', '=', 'invoices.id')
                ->whereNull('invoices.deleted_at')
                ->where('payments.status', PaymentStatus::COMPLETED->value)
                ->whereNotIn('invoices.status', ['draft', 'cancelled'])
                ->whereNotExists(function ($sub) {
                    $sub->select(DB::raw(1))
                        ->from('payment_allocations')
                        ->whereColumn('payment_allocations.payment_id', 'payments.id');
                });

            if ($ayId !== null) {
                $legacyQuery->where('invoices.academic_year_id', $ayId);
            }
            if ($semId !== null) {
                $legacyQuery->where('invoices.semester_id', $semId);
            }
            if ($programId !== null) {
                $legacyQuery->where('invoices.program_id', $programId);
            }
            if ($methodFilter !== null) {
                $legacyQuery->where('payments.payment_method', $methodFilter);
            }
            if ($providerFilter !== null) {
                $this->applyProviderFilter($legacyQuery, $providerFilter);
            }
            if ($dateFrom !== null) {
                $legacyQuery->whereDate('payments.payment_date', '>=', $dateFrom);
            }
            if ($dateTo !== null) {
                $legacyQuery->whereDate('payments.payment_date', '<=', $dateTo);
            }

            $legacyRows = $legacyQuery->select([
                'payments.id as payment_id',
                'payments.payment_method',
                'payments.provider',
                'payments.payment_date',
                'payments.amount as amt',
                'invoices.amount as invoice_amount',
                'invoices.program_id as invoice_program_id',
            ])->get();

            foreach ($allocRows->concat($legacyRows) as $row) {
                $amt = Money::fromDecimalString($row->amt ?? '0.00');
                if (isset($row->invoice_amount)) {
                    $amt = Money::min($amt, Money::fromDecimalString($row->invoice_amount));
                }
                $totalCollected = Money::add($totalCollected, $amt);
                $totalAllocated = Money::add($totalAllocated, $amt);
                $paymentIds[$row->payment_id] = true;

                $methodStr = (string) ($row->payment_method ?: 'cash');
                $provStr = $this->resolveProviderKey($row->provider, $methodStr);
                $monthKey = substr((string) ($row->payment_date ?? now()->toDateString()), 0, 7);

                $this->incrementMethodBucket($byMethod, $methodStr, $amt);
                $this->incrementProviderBucket($byProvider, $provStr, $amt);
                $this->incrementMonthBucket($monthlyBuckets, $monthKey, $amt);

                $pKey = (int) ($row->invoice_program_id ?? 0);
                if (isset($programBuckets[$pKey])) {
                    $programBuckets[$pKey]['collected'] = Money::add($programBuckets[$pKey]['collected'], $amt);
                }
            }
        }

        // Compute net student-scoped receivables vs credit cleanly when global or period-scoped
        $outstandingStr = Money::maxZero(Money::sub($totalInvoiced, $totalAllocated));
        $creditStr = '0.00';

        if (! $isPeriodScoped && $programId === null && $methodFilter === null && $providerFilter === null && $dateFrom === null && $dateTo === null) {
            // Exact alignment with Dashboard & StudentAccount net standing balances across active + archived student ledgers
            $perStudentInvoiced = [];
            Invoice::query()
                ->whereNotIn('status', ['draft', 'cancelled'])
                ->select(['id', 'student_profile_id', 'amount'])
                ->chunkById(500, function ($rows) use (&$perStudentInvoiced) {
                    foreach ($rows as $row) {
                        $sid = (int) $row->student_profile_id;
                        $perStudentInvoiced[$sid] = Money::add($perStudentInvoiced[$sid] ?? '0.00', $row->amount ?? '0.00');
                    }
                });

            $perStudentPaid = [];
            Payment::query()
                ->where('status', PaymentStatus::COMPLETED->value)
                ->select(['id', 'student_profile_id', 'amount'])
                ->chunkById(500, function ($rows) use (&$perStudentPaid) {
                    foreach ($rows as $row) {
                        $sid = (int) $row->student_profile_id;
                        $perStudentPaid[$sid] = Money::add($perStudentPaid[$sid] ?? '0.00', $row->amount ?? '0.00');
                    }
                });

            $allSids = array_unique(array_merge(array_keys($perStudentInvoiced), array_keys($perStudentPaid)));
            $netBal = '0.00';
            $netCredit = '0.00';
            foreach ($allSids as $sid) {
                $b = $perStudentInvoiced[$sid] ?? '0.00';
                $p = $perStudentPaid[$sid] ?? '0.00';
                if (Money::compare($b, $p) > 0) {
                    $netBal = Money::add($netBal, Money::sub($b, $p));
                } elseif (Money::compare($p, $b) > 0) {
                    $netCredit = Money::add($netCredit, Money::sub($p, $b));
                }
            }
            $outstandingStr = $netBal;
            $creditStr = $netCredit;
        }

        // Pending / unverified M-Pesa attempts (explicitly NOT counted in total_collected)
        $pendingMpesaQuery = MpesaTransaction::query()->whereIn('status', ['initiated', 'pending_verification']);
        if ($dateFrom !== null) {
            $pendingMpesaQuery->whereDate('created_at', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $pendingMpesaQuery->whereDate('created_at', '<=', $dateTo);
        }
        $pendingMpesaCount = 0;
        $pendingMpesaAmount = '0.00';
        foreach ($pendingMpesaQuery->get(['id', 'amount']) as $mp) {
            $pendingMpesaCount++;
            $pendingMpesaAmount = Money::add($pendingMpesaAmount, $mp->amount ?? '0.00');
        }

        $totalInvoicedFloat = Money::toFloat($totalInvoiced);
        $totalCollectedFloat = Money::toFloat($totalCollected);
        $collectionRate = $totalInvoicedFloat > 0
            ? round(min(100.0, ($totalCollectedFloat / $totalInvoicedFloat) * 100), 1)
            : 0.0;

        $methodCollection = array_values(array_map(fn ($b) => (object) [
            'payment_method' => $b['method'],
            'method' => $b['method'],
            'label' => $b['label'],
            'count' => $b['count'],
            'total' => Money::toFloat($b['total']),
        ], $byMethod));
        usort($methodCollection, static fn ($a, $b) => $b->total <=> $a->total);

        $providerCollection = array_values(array_map(fn ($b) => [
            'provider' => $b['provider'],
            'label' => $b['label'],
            'count' => $b['count'],
            'total' => Money::toFloat($b['total']),
        ], $byProvider));
        usort($providerCollection, static fn ($a, $b) => $b['total'] <=> $a['total']);

        $programCollection = array_values(array_map(function ($b) {
            $invF = Money::toFloat($b['invoiced']);
            $colF = Money::toFloat($b['collected']);
            $outStr = Money::maxZero(Money::sub($b['invoiced'], $b['collected']));

            return [
                'program_id' => $b['program_id'],
                'program_code' => $b['program_code'],
                'program_name' => $b['program_name'],
                'invoices_count' => $b['invoices_count'],
                'total_invoiced' => $invF,
                'total_collected' => $colF,
                'outstanding_balance' => Money::toFloat($outStr),
                'collection_rate' => $invF > 0 ? round(min(100.0, ($colF / $invF) * 100), 1) : 0.0,
            ];
        }, $programBuckets));
        usort($programCollection, static fn ($a, $b) => $b['total_invoiced'] <=> $a['total_invoiced']);

        ksort($monthlyBuckets);
        $trend = array_values(array_map(static fn ($m) => [
            'month' => $m['month'],
            'count' => $m['count'],
            'collected' => Money::toFloat($m['total']),
        ], $monthlyBuckets));

        return [
            // Backward-compatible Stage 12 keys
            'total_collected' => $totalCollectedFloat,
            'number_of_payments' => count($paymentIds),
            'collection_by_method' => $methodCollection,
            // Stage 6.6 comprehensive KPI summary
            'currency' => $this->defaultCurrency(),
            'is_period_scoped' => $isPeriodScoped,
            'summary' => [
                'total_invoiced' => $totalInvoicedFloat,
                'total_collected' => $totalCollectedFloat,
                'total_allocated' => Money::toFloat($totalAllocated),
                'total_unallocated' => Money::toFloat($totalUnallocated),
                'outstanding_balance' => Money::toFloat($outstandingStr),
                'overpayment_credit' => Money::toFloat($creditStr),
                'collection_rate' => $collectionRate,
                'number_of_invoices' => $activeInvoiceCount,
                'number_of_payments' => count($paymentIds),
                'draft_invoices_count' => $draftCount,
                'draft_invoices_amount' => Money::toFloat($draftAmount),
                'cancelled_invoices_count' => $cancelledCount,
                'cancelled_invoices_amount' => Money::toFloat($cancelledAmount),
                'pending_mpesa_count' => $pendingMpesaCount,
                'pending_mpesa_amount' => Money::toFloat($pendingMpesaAmount),
            ],
            'collection_by_provider' => $providerCollection,
            'collection_by_program' => $programCollection,
            'period_trend' => $trend,
        ];
    }

    /**
     * Report 2: Student Outstanding Balances (also backs /api/reports/finance/defaulters with strict PII masking).
     *
     * @param  array<string, mixed>  $filters
     * @return LengthAwarePaginator|array<string, mixed>
     */
    public function getOutstandingBalancesReport(array $filters = [], bool $legacyDefaultersFormat = false): LengthAwarePaginator|array
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $programId = ! empty($filters['program_id']) ? (int) $filters['program_id'] : null;
        $classGroupId = ! empty($filters['class_group_id']) ? (int) $filters['class_group_id'] : null;
        $accountStatus = ! empty($filters['account_status']) && $filters['account_status'] !== 'all'
            ? (string) $filters['account_status']
            : null;
        $balanceState = (string) ($filters['balance_state'] ?? ($legacyDefaultersFormat ? 'owing' : 'owing'));
        $minBalance = isset($filters['min_balance']) && $filters['min_balance'] !== ''
            ? Money::toFloat($filters['min_balance'])
            : null;
        $includeArchived = filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? ($legacyDefaultersFormat ? 25 : 20))));

        $query = StudentAccount::query()
            ->with([
                'student' => fn ($q) => ($includeArchived ? $q->withTrashed() : $q)
                    ->select(['id', 'admission_number', 'first_name', 'last_name', 'program_id', 'status', 'deleted_at'])
                    ->with('program:id,code,name,level'),
            ]);

        if (! $includeArchived) {
            $query->whereHas('student');
        }

        if ($balanceState === 'owing') {
            $query->where('balance', '>', 0);
        } elseif ($balanceState === 'credit') {
            $query->where('credit_balance', '>', 0);
        } elseif ($balanceState === 'cleared') {
            $query->where('balance', '<=', 0)->where('credit_balance', '<=', 0);
        }

        if ($minBalance !== null) {
            $query->where('balance', '>=', $minBalance);
        }

        if ($accountStatus !== null) {
            $query->where('status', $accountStatus);
        }

        if ($programId !== null) {
            $query->whereHas('student', function ($q) use ($programId, $includeArchived) {
                if ($includeArchived) {
                    $q->withTrashed();
                }
                $q->where('program_id', $programId);
            });
        }

        if ($classGroupId !== null) {
            $query->whereHas('student', function ($q) use ($classGroupId, $includeArchived) {
                if ($includeArchived) {
                    $q->withTrashed();
                }
                $q->whereHas('enrollments', fn ($eq) => $eq->where('class_group_id', $classGroupId)->where('status', 'active'));
            });
        }

        if ($search !== '') {
            $query->where(function ($q) use ($search, $includeArchived) {
                $q->where('account_number', 'like', "%{$search}%")
                    ->orWhereHas('student', function ($sq) use ($search, $includeArchived) {
                        if ($includeArchived) {
                            $sq->withTrashed();
                        }
                        $sq->where('admission_number', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                    });
            });
        }

        // Compute summary totals cleanly over filtered rows
        $sumBilled = '0.00';
        $sumPaid = '0.00';
        $sumOutstanding = '0.00';
        $sumCredit = '0.00';
        $totalAccounts = 0;

        (clone $query)
            ->select(['id', 'total_billed', 'total_paid', 'balance', 'credit_balance'])
            ->chunkById(500, function ($rows) use (&$sumBilled, &$sumPaid, &$sumOutstanding, &$sumCredit, &$totalAccounts) {
                foreach ($rows as $row) {
                    $totalAccounts++;
                    $sumBilled = Money::add($sumBilled, $row->total_billed ?? '0.00');
                    $sumPaid = Money::add($sumPaid, $row->total_paid ?? '0.00');
                    $sumOutstanding = Money::add($sumOutstanding, Money::maxZero($row->balance ?? '0.00'));
                    $sumCredit = Money::add($sumCredit, Money::maxZero($row->credit_balance ?? '0.00'));
                }
            });

        $paginator = $query->orderByDesc('balance')->orderBy('id')->paginate($perPage);

        // Strictly preserve Phase12ReportsTest response shape on /defaulters while stripping all sensitive PII
        if ($legacyDefaultersFormat) {
            $paginator->getCollection()->each(function (StudentAccount $account) {
                $account->makeHidden(['remarks', 'created_by', 'updated_by']);
                if ($account->student) {
                    $account->student->makeHidden([
                        'national_id',
                        'date_of_birth',
                        'phone',
                        'alternative_phone',
                        'address',
                        'other_names',
                        'user_id',
                    ]);
                }
            });

            return $paginator;
        }

        // Enrich current page with active class group & live unallocated/open invoice stats in 3 batched queries (no N+1)
        $studentIds = $paginator->getCollection()->pluck('student_profile_id')->filter()->unique()->values()->all();

        $enrollmentsByStudent = StudentEnrollment::query()
            ->whereIn('student_profile_id', $studentIds)
            ->with('classGroup:id,code,name')
            ->orderByRaw("CASE WHEN status = 'active' THEN 0 ELSE 1 END")
            ->orderByDesc('id')
            ->get(['id', 'student_profile_id', 'class_group_id', 'status'])
            ->unique('student_profile_id')
            ->keyBy('student_profile_id');

        $openInvoicesMap = [];
        if (! empty($studentIds)) {
            $todayStr = now()->toDateString();
            Invoice::query()
                ->whereIn('student_profile_id', $studentIds)
                ->whereIn('status', InvoiceStatus::openDbValues())
                ->get(['id', 'student_profile_id', 'status', 'due_date'])
                ->each(function (Invoice $inv) use (&$openInvoicesMap, $todayStr) {
                    $sid = (int) $inv->student_profile_id;
                    $openInvoicesMap[$sid] ??= ['open' => 0, 'overdue' => 0];
                    $openInvoicesMap[$sid]['open']++;
                    if ($inv->status === 'overdue' || ($inv->due_date && $inv->due_date->format('Y-m-d') < $todayStr)) {
                        $openInvoicesMap[$sid]['overdue']++;
                    }
                });
        }

        $unallocMap = [];
        if (! empty($studentIds)) {
            Payment::query()
                ->whereIn('student_profile_id', $studentIds)
                ->where('status', PaymentStatus::COMPLETED->value)
                ->withCount('allocations')
                ->get(['id', 'student_profile_id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount'])
                ->each(function (Payment $p) use (&$unallocMap) {
                    $sid = (int) $p->student_profile_id;
                    $amt = Money::fromDecimalString($p->amount ?? '0.00');
                    $alloc = Money::fromDecimalString($p->allocated_amount ?? '0.00');
                    $hasAlloc = (int) ($p->allocations_count ?? 0) > 0;
                    if (! $hasAlloc && ! Money::isPositive($alloc) && $p->invoice_id === null && ! Money::isPositive($p->unallocated_amount ?? '0.00')) {
                        $u = $amt;
                    } elseif ($p->unallocated_amount !== null && (Money::isPositive($p->unallocated_amount) || Money::isPositive($alloc) || $p->invoice_id !== null)) {
                        $u = Money::fromDecimalString($p->unallocated_amount);
                    } else {
                        $u = Money::maxZero(Money::sub($amt, $alloc));
                    }
                    $unallocMap[$sid] = Money::add($unallocMap[$sid] ?? '0.00', $u);
                });
        }

        $rows = $paginator->getCollection()->map(function (StudentAccount $acct) use ($enrollmentsByStudent, $openInvoicesMap, $unallocMap) {
            $sid = (int) $acct->student_profile_id;
            $student = $acct->student;
            $enr = $enrollmentsByStudent->get($sid);
            $statusVal = $acct->status instanceof StudentAccountStatus ? $acct->status->value : (string) ($acct->status ?: 'active');

            return [
                'id' => $acct->id,
                'student_account_id' => $acct->id,
                'student_profile_id' => $sid,
                'account_number' => $acct->account_number,
                'admission_number' => $student?->admission_number ?? 'N/A',
                'student_name' => $student ? trim($student->first_name.' '.$student->last_name) : 'Archived Student',
                'is_archived' => $student ? $student->trashed() : true,
                'program' => $student?->program ? [
                    'id' => $student->program->id,
                    'code' => $student->program->code,
                    'name' => $student->program->name,
                ] : null,
                'class_group' => $enr?->classGroup ? [
                    'id' => $enr->classGroup->id,
                    'code' => $enr->classGroup->code,
                    'name' => $enr->classGroup->name,
                ] : null,
                'currency' => $acct->currency ?: $this->defaultCurrency(),
                'total_billed' => Money::toFloat($acct->total_billed ?? '0.00'),
                'total_paid' => Money::toFloat($acct->total_paid ?? '0.00'),
                'balance' => Money::toFloat($acct->balance ?? '0.00'),
                'credit_balance' => Money::toFloat($acct->credit_balance ?? '0.00'),
                'unallocated_credit' => Money::toFloat($unallocMap[$sid] ?? '0.00'),
                'open_invoices_count' => $openInvoicesMap[$sid]['open'] ?? 0,
                'overdue_invoices_count' => $openInvoicesMap[$sid]['overdue'] ?? 0,
                'account_status' => $statusVal,
                'account_status_label' => StudentAccountStatus::tryFrom($statusVal)?->label() ?? ucfirst($statusVal),
            ];
        })->values()->all();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'total_accounts' => $totalAccounts,
                'total_billed' => Money::toFloat($sumBilled),
                'total_paid' => Money::toFloat($sumPaid),
                'total_outstanding' => Money::toFloat($sumOutstanding),
                'total_credit' => Money::toFloat($sumCredit),
                'currency' => $this->defaultCurrency(),
            ],
        ];
    }

    /**
     * Report 3: Invoice Report (excludes Draft & Cancelled from billable totals and isolates them transparently).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getInvoiceReport(array $filters = []): array
    {
        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $query = $this->buildInvoiceReportQuery($filters, $dateFrom, $dateTo);

        // Authoritative totals via chunked BCMath preserving Draft & Cancelled exclusion
        $billableCount = 0;
        $totalInvoiced = '0.00';
        $totalPaid = '0.00';
        $totalOutstanding = '0.00';
        $overdueCount = 0;
        $overdueAmount = '0.00';
        $draftCount = 0;
        $draftAmount = '0.00';
        $cancelledCount = 0;
        $cancelledAmount = '0.00';
        $todayStr = now()->toDateString();

        (clone $query)
            ->select(['id', 'status', 'amount', 'amount_paid', 'due_date'])
            ->chunkById(500, function ($rows) use (
                &$billableCount,
                &$totalInvoiced,
                &$totalPaid,
                &$totalOutstanding,
                &$overdueCount,
                &$overdueAmount,
                &$draftCount,
                &$draftAmount,
                &$cancelledCount,
                &$cancelledAmount,
                $todayStr
            ) {
                foreach ($rows as $inv) {
                    $amt = Money::fromDecimalString($inv->amount ?? '0.00');
                    $paid = Money::fromDecimalString($inv->amount_paid ?? '0.00');
                    $status = (string) $inv->status;

                    if ($status === InvoiceStatus::DRAFT->value) {
                        $draftCount++;
                        $draftAmount = Money::add($draftAmount, $amt);

                        continue;
                    }
                    if ($status === InvoiceStatus::CANCELLED->value) {
                        $cancelledCount++;
                        $cancelledAmount = Money::add($cancelledAmount, $amt);

                        continue;
                    }

                    $billableCount++;
                    $rem = Money::maxZero(Money::sub($amt, $paid));
                    $totalInvoiced = Money::add($totalInvoiced, $amt);
                    $totalPaid = Money::add($totalPaid, $paid);
                    $totalOutstanding = Money::add($totalOutstanding, $rem);

                    if ($status === InvoiceStatus::OVERDUE->value || ($inv->due_date && $inv->due_date->format('Y-m-d') < $todayStr && Money::isPositive($rem))) {
                        $overdueCount++;
                        $overdueAmount = Money::add($overdueAmount, $rem);
                    }
                }
            });

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $paginator = (clone $query)
            ->with([
                'student:id,admission_number,first_name,last_name,program_id,status,deleted_at',
                'program:id,code,name',
                'academicYear:id,code,name',
                'semester:id,code,name',
            ])
            ->withCount('items')
            ->orderByDesc('id')
            ->paginate($perPage);

        $rows = InvoiceResource::collection($paginator->getCollection())->resolve();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'currency' => $this->defaultCurrency(),
                'billable_count' => $billableCount,
                'total_invoiced' => Money::toFloat($totalInvoiced),
                'total_paid' => Money::toFloat($totalPaid),
                'total_outstanding' => Money::toFloat($totalOutstanding),
                'overdue_count' => $overdueCount,
                'overdue_amount' => Money::toFloat($overdueAmount),
                'draft_count' => $draftCount,
                'draft_amount' => Money::toFloat($draftAmount),
                'cancelled_count' => $cancelledCount,
                'cancelled_amount' => Money::toFloat($cancelledAmount),
            ],
        ];
    }

    /**
     * Report 4: Payment Report (only completed payments count toward confirmed totals).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getPaymentReport(array $filters = []): array
    {
        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $query = $this->buildPaymentReportQuery($filters, $dateFrom, $dateTo);

        $confirmedCount = 0;
        $confirmedTotal = '0.00';
        $allocatedTotal = '0.00';
        $unallocatedTotal = '0.00';
        $excludedCount = 0;
        $excludedTotal = '0.00';

        (clone $query)
            ->withCount('allocations')
            ->select(['id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount', 'status'])
            ->chunkById(500, function ($rows) use (
                &$confirmedCount,
                &$confirmedTotal,
                &$allocatedTotal,
                &$unallocatedTotal,
                &$excludedCount,
                &$excludedTotal
            ) {
                foreach ($rows as $pmt) {
                    $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
                    if ($pmt->status !== PaymentStatus::COMPLETED->value) {
                        $excludedCount++;
                        $excludedTotal = Money::add($excludedTotal, $amt);

                        continue;
                    }

                    $confirmedCount++;
                    $confirmedTotal = Money::add($confirmedTotal, $amt);

                    $alloc = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
                    $hasAlloc = (int) ($pmt->allocations_count ?? 0) > 0;
                    if (! $hasAlloc && ! Money::isPositive($alloc) && $pmt->invoice_id === null && ! Money::isPositive($pmt->unallocated_amount ?? '0.00')) {
                        $unalloc = $amt;
                    } elseif ($pmt->unallocated_amount !== null && (Money::isPositive($pmt->unallocated_amount) || Money::isPositive($alloc) || $pmt->invoice_id !== null)) {
                        $unalloc = Money::fromDecimalString($pmt->unallocated_amount);
                    } else {
                        $unalloc = Money::maxZero(Money::sub($amt, $alloc));
                    }

                    $allocatedTotal = Money::add($allocatedTotal, Money::sub($amt, $unalloc));
                    $unallocatedTotal = Money::add($unallocatedTotal, $unalloc);
                }
            });

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $paginator = (clone $query)
            ->with([
                'student:id,admission_number,first_name,last_name,program_id,deleted_at',
                'student.program:id,code,name',
                'processor:id,name',
                'creator:id,name',
                'verifier:id,name',
                'reconciler:id,name',
            ])
            ->withCount('allocations')
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->paginate($perPage);

        $rows = $paginator->getCollection()->map(function (Payment $pmt) {
            $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
            $alloc = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
            $hasAlloc = (int) ($pmt->allocations_count ?? 0) > 0;
            if (! $hasAlloc && ! Money::isPositive($alloc) && $pmt->invoice_id === null && ! Money::isPositive($pmt->unallocated_amount ?? '0.00')) {
                $unalloc = $pmt->status === PaymentStatus::COMPLETED->value ? $amt : '0.00';
            } elseif ($pmt->unallocated_amount !== null && (Money::isPositive($pmt->unallocated_amount) || Money::isPositive($alloc) || $pmt->invoice_id !== null)) {
                $unalloc = Money::fromDecimalString($pmt->unallocated_amount);
            } else {
                $unalloc = Money::maxZero(Money::sub($amt, $alloc));
            }
            $applied = $pmt->status === PaymentStatus::COMPLETED->value ? Money::sub($amt, $unalloc) : '0.00';

            $allocState = $pmt->status !== PaymentStatus::COMPLETED->value
                ? 'not_applicable'
                : (Money::compare($applied, '0.00') <= 0
                    ? 'unallocated'
                    : (Money::compare($unalloc, '0.00') <= 0 ? 'allocated' : 'partial'));

            $verif = $pmt->verification_status ?: PaymentVerificationStatus::MANUAL_ENTRY->value;
            $methodStr = (string) ($pmt->payment_method ?: 'cash');

            return [
                'id' => $pmt->id,
                'receipt_number' => $pmt->receipt_number ?: 'RCP-'.str_pad((string) $pmt->id, 6, '0', STR_PAD_LEFT),
                'student_profile_id' => $pmt->student_profile_id,
                'student_name' => $pmt->student_name_snapshot ?: ($pmt->student ? trim($pmt->student->first_name.' '.$pmt->student->last_name) : 'Student'),
                'admission_number' => $pmt->admission_number_snapshot ?: ($pmt->student?->admission_number ?? 'N/A'),
                'program_name' => $pmt->student?->program ? "{$pmt->student->program->code} — {$pmt->student->program->name}" : null,
                'payment_date' => $pmt->payment_date?->format('Y-m-d'),
                'payment_method' => $methodStr,
                'payment_method_label' => PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst(str_replace('_', ' ', $methodStr)),
                'provider' => $this->resolveProviderKey($pmt->provider, $methodStr),
                'provider_label' => $this->providerLabel($this->resolveProviderKey($pmt->provider, $methodStr)),
                'external_reference' => $pmt->external_reference ?: $pmt->reference_number,
                'amount' => Money::toFloat($amt),
                'allocated_amount' => Money::toFloat($applied),
                'unallocated_amount' => Money::toFloat($unalloc),
                'allocation_state' => $allocState,
                'verification_status' => $verif,
                'verification_label' => PaymentVerificationStatus::labelFor($verif),
                'reconciliation_status' => $pmt->reconciled_at ? 'reconciled' : ($verif === PaymentVerificationStatus::GATEWAY_VERIFIED->value ? 'verified' : 'unreconciled'),
                'reconciled_at' => $pmt->reconciled_at?->toIso8601String(),
                'status' => $pmt->status,
                'status_label' => PaymentStatus::tryFrom((string) $pmt->status)?->label() ?? ucfirst((string) $pmt->status),
                'recorded_by' => $pmt->processor?->name ?? $pmt->creator?->name ?? 'System',
            ];
        })->values()->all();

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'currency' => $this->defaultCurrency(),
                'confirmed_count' => $confirmedCount,
                'confirmed_total' => Money::toFloat($confirmedTotal),
                'allocated_total' => Money::toFloat($allocatedTotal),
                'unallocated_total' => Money::toFloat($unallocatedTotal),
                'excluded_non_completed_count' => $excludedCount,
                'excluded_non_completed_total' => Money::toFloat($excludedTotal),
            ],
        ];
    }

    /**
     * Report 5: Payment Allocation Report without double counting split or unallocated payments.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAllocationReport(array $filters = []): array
    {
        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $query = $this->buildAllocationReportQuery($filters, $dateFrom, $dateTo);

        $allocationCount = 0;
        $totalAllocated = '0.00';
        $seenPayments = [];
        $uniquePaymentsGross = '0.00';
        $uniquePaymentsUnallocated = '0.00';

        (clone $query)
            ->with('payment:id,amount,unallocated_amount')
            ->select(['id', 'payment_id', 'amount'])
            ->chunkById(500, function ($rows) use (
                &$allocationCount,
                &$totalAllocated,
                &$seenPayments,
                &$uniquePaymentsGross,
                &$uniquePaymentsUnallocated
            ) {
                foreach ($rows as $alloc) {
                    $allocationCount++;
                    $totalAllocated = Money::add($totalAllocated, $alloc->amount ?? '0.00');
                    if ($alloc->payment && ! isset($seenPayments[$alloc->payment_id])) {
                        $seenPayments[$alloc->payment_id] = true;
                        $uniquePaymentsGross = Money::add($uniquePaymentsGross, $alloc->payment->amount ?? '0.00');
                        $uniquePaymentsUnallocated = Money::add($uniquePaymentsUnallocated, Money::maxZero($alloc->payment->unallocated_amount ?? '0.00'));
                    }
                }
            });

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $paginator = (clone $query)
            ->with([
                'payment:id,receipt_number,external_reference,reference_number,payment_method,amount,allocated_amount,unallocated_amount,payment_date,status',
                'invoice:id,invoice_number,description,amount,amount_paid,balance,status,academic_year_id,semester_id',
                'student:id,admission_number,first_name,last_name,deleted_at',
                'allocator:id,name',
            ])
            ->orderByDesc('allocated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $rows = $paginator->getCollection()->map(function (PaymentAllocation $alloc) {
            $pmt = $alloc->payment;
            $inv = $alloc->invoice;
            $stu = $alloc->student;
            $unalloc = Money::maxZero($pmt?->unallocated_amount ?? '0.00');
            $allocAmt = Money::fromDecimalString($pmt?->allocated_amount ?? '0.00');
            $allocState = Money::compare($allocAmt, '0.00') <= 0
                ? 'unallocated'
                : (Money::compare($unalloc, '0.00') <= 0 ? 'allocated' : 'partial');

            $methodStr = (string) ($pmt?->payment_method ?? 'cash');

            return [
                'id' => $alloc->id,
                'payment_id' => $alloc->payment_id,
                'receipt_number' => $pmt?->receipt_number ?? "PMT-{$alloc->payment_id}",
                'external_reference' => $pmt?->external_reference ?: $pmt?->reference_number,
                'payment_method' => $methodStr,
                'payment_method_label' => PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst(str_replace('_', ' ', $methodStr)),
                'payment_amount' => Money::toFloat($pmt?->amount ?? '0.00'),
                'unallocated_amount' => Money::toFloat($unalloc),
                'allocation_state' => $allocState,
                'invoice_id' => $alloc->invoice_id,
                'invoice_number' => $inv?->invoice_number ?? "INV-{$alloc->invoice_id}",
                'invoice_description' => $inv?->description,
                'invoice_status' => $inv?->canonicalStatus()?->value ?? ($inv?->status ?? 'issued'),
                'student_profile_id' => $alloc->student_profile_id,
                'student_name' => $stu ? trim($stu->first_name.' '.$stu->last_name) : ($pmt?->student_name_snapshot ?? 'Archived Student'),
                'admission_number' => $stu?->admission_number ?? ($pmt?->admission_number_snapshot ?? 'N/A'),
                'allocated_amount' => Money::toFloat($alloc->amount ?? '0.00'),
                'allocated_at' => $alloc->allocated_at?->toIso8601String() ?? $alloc->created_at?->toIso8601String(),
                'allocated_by' => $alloc->allocator?->name ?? 'System',
            ];
        })->values()->all();

        // Institutional unallocated completed credits for clear visibility
        $unallocatedCreditsTotal = '0.00';
        Payment::query()
            ->where('status', PaymentStatus::COMPLETED->value)
            ->withCount('allocations')
            ->select(['id', 'invoice_id', 'amount', 'allocated_amount', 'unallocated_amount'])
            ->chunkById(500, function ($rows) use (&$unallocatedCreditsTotal) {
                foreach ($rows as $pmt) {
                    $amt = Money::fromDecimalString($pmt->amount ?? '0.00');
                    $alloc = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
                    $hasAlloc = (int) ($pmt->allocations_count ?? 0) > 0;
                    if (! $hasAlloc && ! Money::isPositive($alloc) && $pmt->invoice_id === null && ! Money::isPositive($pmt->unallocated_amount ?? '0.00')) {
                        $u = $amt;
                    } elseif ($pmt->unallocated_amount !== null && (Money::isPositive($pmt->unallocated_amount) || Money::isPositive($alloc) || $pmt->invoice_id !== null)) {
                        $u = Money::fromDecimalString($pmt->unallocated_amount);
                    } else {
                        $u = Money::maxZero(Money::sub($amt, $alloc));
                    }
                    $unallocatedCreditsTotal = Money::add($unallocatedCreditsTotal, $u);
                }
            });

        return [
            'data' => $rows,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => [
                'currency' => $this->defaultCurrency(),
                'allocation_count' => $allocationCount,
                'unique_payments_count' => count($seenPayments),
                'total_allocated' => Money::toFloat($totalAllocated),
                'unique_payments_gross_total' => Money::toFloat($uniquePaymentsGross),
                'unique_payments_unallocated_total' => Money::toFloat($uniquePaymentsUnallocated),
                'institutional_unallocated_credit' => Money::toFloat($unallocatedCreditsTotal),
            ],
        ];
    }

    /**
     * Report 6: M-Pesa & Bank Reconciliation Report reusing Stage 6.5 tables.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getReconciliationReport(array $filters = []): array
    {
        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $source = strtolower(trim((string) ($filters['source'] ?? 'all')));
        $reconStatus = strtolower(trim((string) ($filters['status'] ?? $filters['reconciliation_status'] ?? 'all')));
        $bankImportId = ! empty($filters['bank_import_id']) ? (int) $filters['bank_import_id'] : null;
        $search = trim((string) ($filters['search'] ?? ''));

        $records = collect();

        if ($source === 'all' || $source === 'mpesa') {
            $mpesaQuery = MpesaTransaction::query()
                ->with(['student:id,admission_number,first_name,last_name,deleted_at', 'payment:id,receipt_number,amount', 'reconciler:id,name']);

            if ($reconStatus !== '' && $reconStatus !== 'all') {
                if ($reconStatus === 'pending_verification') {
                    $mpesaQuery->whereIn('status', ['initiated', 'pending_verification']);
                } else {
                    $mpesaQuery->where('reconciliation_status', $reconStatus);
                }
            }
            if ($dateFrom !== null) {
                $mpesaQuery->whereDate('created_at', '>=', $dateFrom);
            }
            if ($dateTo !== null) {
                $mpesaQuery->whereDate('created_at', '<=', $dateTo);
            }
            if ($search !== '') {
                $mpesaQuery->where(function ($q) use ($search) {
                    $q->where('mpesa_receipt_number', 'like', "%{$search}%")
                        ->orWhere('checkout_request_id', 'like', "%{$search}%")
                        ->orWhere('account_reference', 'like', "%{$search}%")
                        ->orWhere('payer_name', 'like', "%{$search}%");
                });
            }

            $mpesaQuery->orderByDesc('id')->limit(500)->get()->each(function (MpesaTransaction $tx) use ($records) {
                $records->push([
                    'uid' => 'mpesa-'.$tx->id,
                    'source' => 'mpesa',
                    'source_label' => $tx->transaction_mode === 'c2b' ? 'M-Pesa Paybill (C2B)' : 'M-Pesa STK Push',
                    'date' => ($tx->transaction_time ?: $tx->created_at)?->format('Y-m-d'),
                    'reference' => $tx->mpesa_receipt_number ?: $tx->checkout_request_id,
                    'description' => "Ref: {$tx->account_reference} | Status: {$tx->status}",
                    'amount' => Money::toFloat($tx->amount ?? '0.00'),
                    'currency' => $tx->currency ?: $this->defaultCurrency(),
                    'status' => $tx->status,
                    'reconciliation_status' => $tx->reconciliation_status ?: 'pending',
                    'student_name' => $tx->student ? trim($tx->student->first_name.' '.$tx->student->last_name) : null,
                    'admission_number' => $tx->student?->admission_number,
                    'receipt_number' => $tx->payment?->receipt_number,
                    'reconciled_at' => $tx->reconciled_at?->toIso8601String(),
                    'reconciled_by' => $tx->reconciler?->name,
                    'resolution_notes' => $tx->resolution_notes ?: $tx->result_desc,
                    'sort_ts' => ($tx->transaction_time ?: $tx->created_at)?->timestamp ?? 0,
                ]);
            });
        }

        if ($source === 'all' || $source === 'bank') {
            $bankQuery = BankStatementLine::query()
                ->with([
                    'statementImport:id,bank_name,file_name,imported_at',
                    'matchedStudent:id,admission_number,first_name,last_name,deleted_at',
                    'matchedPayment:id,receipt_number,amount',
                    'reconciler:id,name',
                ]);

            if ($bankImportId !== null) {
                $bankQuery->where('bank_statement_import_id', $bankImportId);
            }
            if ($reconStatus !== '' && $reconStatus !== 'all') {
                $bankQuery->where('reconciliation_status', $reconStatus);
            }
            if ($dateFrom !== null) {
                $bankQuery->whereDate('transaction_date', '>=', $dateFrom);
            }
            if ($dateTo !== null) {
                $bankQuery->whereDate('transaction_date', '<=', $dateTo);
            }
            if ($search !== '') {
                $bankQuery->where(function ($q) use ($search) {
                    $q->where('bank_reference', 'like', "%{$search}%")
                        ->orWhere('extracted_reference', 'like', "%{$search}%")
                        ->orWhere('narration', 'like', "%{$search}%")
                        ->orWhere('payer_name', 'like', "%{$search}%");
                });
            }

            $bankQuery->orderByDesc('id')->limit(500)->get()->each(function (BankStatementLine $line) use ($records) {
                $records->push([
                    'uid' => 'bank-'.$line->id,
                    'source' => 'bank',
                    'source_label' => $line->statementImport?->bank_name ?? 'Bank CSV Statement',
                    'date' => $line->transaction_date?->format('Y-m-d'),
                    'reference' => $line->bank_reference ?: $line->extracted_reference,
                    'description' => $line->narration ?: $line->statementImport?->file_name,
                    'amount' => Money::toFloat(Money::isPositive($line->credit_amount ?? '0.00') ? $line->credit_amount : ($line->debit_amount ?? '0.00')),
                    'currency' => $line->currency ?: $this->defaultCurrency(),
                    'status' => $line->reconciliation_status,
                    'reconciliation_status' => $line->reconciliation_status,
                    'student_name' => $line->matchedStudent ? trim($line->matchedStudent->first_name.' '.$line->matchedStudent->last_name) : null,
                    'admission_number' => $line->matchedStudent?->admission_number,
                    'receipt_number' => $line->matchedPayment?->receipt_number,
                    'reconciled_at' => $line->reconciled_at?->toIso8601String(),
                    'reconciled_by' => $line->reconciler?->name,
                    'resolution_notes' => $line->resolution_notes ?: $line->mismatch_reason,
                    'sort_ts' => $line->transaction_date?->timestamp ?? $line->created_at?->timestamp ?? 0,
                ]);
            });
        }

        $sorted = $records->sortByDesc('sort_ts')->values();
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $page = max(1, (int) ($filters['page'] ?? 1));
        $total = $sorted->count();
        $sliced = $sorted->slice(($page - 1) * $perPage, $perPage)->map(function (array $row) {
            unset($row['sort_ts']);

            return $row;
        })->values()->all();

        $paginator = new LengthAwarePaginator($sliced, $total, $perPage, $page);

        $imports = BankStatementImport::query()
            ->with('importer:id,name')
            ->orderByDesc('id')
            ->limit(15)
            ->get()
            ->map(fn (BankStatementImport $b) => [
                'id' => $b->id,
                'bank_name' => $b->bank_name,
                'file_name' => $b->file_name,
                'total_rows' => (int) $b->total_rows,
                'matched_rows' => (int) $b->matched_rows,
                'unmatched_rows' => (int) $b->unmatched_rows,
                'duplicate_rows' => (int) $b->duplicate_rows,
                'reconciled_rows' => (int) $b->reconciled_rows,
                'imported_by' => $b->importer?->name ?? 'System',
                'imported_at' => $b->imported_at?->toIso8601String(),
            ])->values()->all();

        $summary = $this->reconciliationService->getSummary();
        $summary['bank_counts_breakdown'] = [
            'duplicate' => BankStatementLine::where('reconciliation_status', 'duplicate')->count(),
            'amount_mismatch' => BankStatementLine::where('reconciliation_status', 'amount_mismatch')->count(),
            'reference_mismatch' => BankStatementLine::where('reconciliation_status', 'reference_mismatch')->count(),
            'ignored' => BankStatementLine::where('reconciliation_status', 'ignored')->count(),
        ];

        return [
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'summary' => $summary,
            'imports' => $imports,
        ];
    }

    /**
     * Report 7: Student Financial Statement delegating exclusively to authoritative StudentLedgerService.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getStudentStatementReport(int $studentProfileId, array $filters = []): array
    {
        return $this->ledgerService->buildStudentStatement($studentProfileId, $filters, true);
    }

    /**
     * Streaming RFC-4180 CSV export with formula injection neutralization and flat memory footprint.
     *
     * @param  array<string, mixed>  $filters
     */
    public function streamCsvExport(string $reportType, array $filters, User $actor): StreamedResponse
    {
        $validTypes = [
            'collection',
            'outstanding_balances',
            'invoices',
            'payments',
            'allocations',
            'reconciliation',
            'statement',
        ];

        if (! in_array($reportType, $validTypes, true)) {
            throw ValidationException::withMessages([
                'report_type' => "Unsupported report export type '{$reportType}'.",
            ]);
        }

        if ($reportType === 'statement') {
            $studentId = (int) ($filters['student_profile_id'] ?? 0);
            if ($studentId <= 0 || ! StudentProfile::withTrashed()->whereKey($studentId)->exists()) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Select a valid student profile to export a financial statement.',
                ]);
            }
        }

        $dateFrom = $this->normalizeDate($filters['date_from'] ?? $filters['from'] ?? null);
        $dateTo = $this->normalizeDate($filters['date_to'] ?? $filters['to'] ?? null);
        $this->assertValidDateRange($dateFrom, $dateTo);

        $this->auditService->log(
            'finance_report_exported',
            null,
            null,
            ['report_type' => $reportType, 'filters' => array_filter($filters, static fn ($v) => $v !== null && $v !== '')],
            "Exported '{$reportType}' finance report CSV"
        );

        $filename = "emining-finance-{$reportType}-".now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($reportType, $filters, $dateFrom, $dateTo) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // UTF-8 BOM for clean spreadsheet encoding
            fwrite($out, "\xEF\xBB\xBF");

            match ($reportType) {
                'collection' => $this->writeCollectionCsv($out, $filters),
                'outstanding_balances' => $this->writeOutstandingBalancesCsv($out, $filters),
                'invoices' => $this->writeInvoicesCsv($out, $filters, $dateFrom, $dateTo),
                'payments' => $this->writePaymentsCsv($out, $filters, $dateFrom, $dateTo),
                'allocations' => $this->writeAllocationsCsv($out, $filters, $dateFrom, $dateTo),
                'reconciliation' => $this->writeReconciliationCsv($out, $filters),
                'statement' => $this->writeStatementCsv($out, $filters),
            };

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
        ]);
    }

    /**
     * Neutralize spreadsheet formula injection payloads (`=`, `+`, `-`, `@`, `\t`, `\r`) before writing CSV cells.
     */
    public function escapeCsvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        $str = str_replace(["\r\n", "\r", "\n"], ' ', (string) $value);
        if ($str === '') {
            return '';
        }

        // Check both raw leading char and leading whitespace followed by formula trigger char
        $trimmedLeft = ltrim($str, " \t\n\r\0\x0B");
        $firstRaw = $str[0];
        $firstTrimmed = $trimmedLeft !== '' ? $trimmedLeft[0] : '';

        if (
            in_array($firstRaw, ['=', '+', '-', '@', "\t", "\r"], true)
            || in_array($firstTrimmed, ['=', '+', '-', '@'], true)
        ) {
            // Preserve legitimate negative formatted currency/numbers only if strictly numeric `-123.45`?
            // OWASP strict rule prefixes ALL formula-prefix chars with `'` so `-1+1` or `=CMD()` can never execute.
            if (! preg_match('/^-\d+(\.\d+)?$/', trim($str))) {
                return "'".$str;
            }
        }

        return $str;
    }

    /**
     * @param  resource  $out
     * @param  array<int, mixed>  $row
     */
    private function writeSafeCsvRow($out, array $row): void
    {
        fputcsv($out, array_map(fn ($cell) => $this->escapeCsvCell($cell), $row));
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeCollectionCsv($out, array $filters): void
    {
        $report = $this->getFeeCollectionReport($filters);
        $summary = $report['summary'];

        $this->writeSafeCsvRow($out, ['Metric', 'Amount / Value']);
        $this->writeSafeCsvRow($out, ['Total Invoiced (Active Non-Draft/Non-Cancelled)', Money::fromDecimalString($summary['total_invoiced'])]);
        $this->writeSafeCsvRow($out, ['Total Confirmed Payments', Money::fromDecimalString($summary['total_collected'])]);
        $this->writeSafeCsvRow($out, ['Total Allocated Payments', Money::fromDecimalString($summary['total_allocated'])]);
        $this->writeSafeCsvRow($out, ['Unallocated Verified Credits', Money::fromDecimalString($summary['total_unallocated'])]);
        $this->writeSafeCsvRow($out, ['Outstanding Balance', Money::fromDecimalString($summary['outstanding_balance'])]);
        $this->writeSafeCsvRow($out, ['Overpayment Credit', Money::fromDecimalString($summary['overpayment_credit'])]);
        $this->writeSafeCsvRow($out, ['Collection Rate (%)', $summary['collection_rate']]);
        $this->writeSafeCsvRow($out, []);
        $this->writeSafeCsvRow($out, ['Payment Method', 'Payments Count', 'Total Collected']);
        foreach ($report['collection_by_method'] as $m) {
            $this->writeSafeCsvRow($out, [$m->label, $m->count, Money::fromDecimalString($m->total)]);
        }
        $this->writeSafeCsvRow($out, []);
        $this->writeSafeCsvRow($out, ['Program Code', 'Program Name', 'Invoices Count', 'Total Invoiced', 'Total Collected', 'Outstanding', 'Collection Rate (%)']);
        foreach ($report['collection_by_program'] as $p) {
            $this->writeSafeCsvRow($out, [
                $p['program_code'],
                $p['program_name'],
                $p['invoices_count'],
                Money::fromDecimalString($p['total_invoiced']),
                Money::fromDecimalString($p['total_collected']),
                Money::fromDecimalString($p['outstanding_balance']),
                $p['collection_rate'],
            ]);
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeOutstandingBalancesCsv($out, array $filters): void
    {
        $this->writeSafeCsvRow($out, [
            'Account #',
            'Admission #',
            'Student Name',
            'Program',
            'Currency',
            'Total Billed',
            'Total Paid',
            'Outstanding Balance',
            'Credit Balance',
            'Account Status',
        ]);

        $includeArchived = filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $balanceState = (string) ($filters['balance_state'] ?? 'owing');
        $query = StudentAccount::query()
            ->with([
                'student' => fn ($q) => ($includeArchived ? $q->withTrashed() : $q)
                    ->select(['id', 'admission_number', 'first_name', 'last_name', 'program_id', 'deleted_at'])
                    ->with('program:id,code,name'),
            ]);

        if (! $includeArchived) {
            $query->whereHas('student');
        }
        if ($balanceState === 'owing') {
            $query->where('balance', '>', 0);
        } elseif ($balanceState === 'credit') {
            $query->where('credit_balance', '>', 0);
        } elseif ($balanceState === 'cleared') {
            $query->where('balance', '<=', 0)->where('credit_balance', '<=', 0);
        }
        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->whereHas('student', function ($q) use ($programId, $includeArchived) {
                if ($includeArchived) {
                    $q->withTrashed();
                }
                $q->where('program_id', $programId);
            });
        }
        if (! empty($filters['class_group_id'])) {
            $classGroupId = (int) $filters['class_group_id'];
            $query->whereHas('student', function ($q) use ($classGroupId, $includeArchived) {
                if ($includeArchived) {
                    $q->withTrashed();
                }
                $q->whereHas('classes', fn ($cq) => $cq->where('classes.id', $classGroupId)->where('class_student.status', 'active'));
            });
        }
        if (isset($filters['min_balance']) && $filters['min_balance'] !== '' && is_numeric($filters['min_balance'])) {
            $query->where('balance', '>=', (float) $filters['min_balance']);
        }
        if (! empty($filters['account_status']) && $filters['account_status'] !== 'all') {
            $query->where('status', (string) $filters['account_status']);
        }
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search, $includeArchived) {
                $q->where('account_number', 'like', "%{$search}%")
                    ->orWhereHas('student', function ($sq) use ($search, $includeArchived) {
                        if ($includeArchived) {
                            $sq->withTrashed();
                        }
                        $sq->where('admission_number', 'like', "%{$search}%")
                            ->orWhere('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%");
                    });
            });
        }

        $query->orderByDesc('balance')->orderBy('id')->chunk(500, function ($rows) use ($out) {
            foreach ($rows as $acct) {
                $student = $acct->student;
                $statusVal = $acct->status instanceof StudentAccountStatus ? $acct->status->value : (string) ($acct->status ?: 'active');
                $this->writeSafeCsvRow($out, [
                    $acct->account_number,
                    $student?->admission_number ?? 'N/A',
                    $student ? trim($student->first_name.' '.$student->last_name) : 'Archived Student',
                    $student?->program ? "{$student->program->code} — {$student->program->name}" : 'N/A',
                    $acct->currency ?: $this->defaultCurrency(),
                    Money::fromDecimalString($acct->total_billed ?? '0.00'),
                    Money::fromDecimalString($acct->total_paid ?? '0.00'),
                    Money::fromDecimalString($acct->balance ?? '0.00'),
                    Money::fromDecimalString($acct->credit_balance ?? '0.00'),
                    StudentAccountStatus::tryFrom($statusVal)?->label() ?? ucfirst($statusVal),
                ]);
            }
        });
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeInvoicesCsv($out, array $filters, ?string $dateFrom, ?string $dateTo): void
    {
        $this->writeSafeCsvRow($out, [
            'Invoice #',
            'Issue Date',
            'Due Date',
            'Admission #',
            'Student Name',
            'Program',
            'Description',
            'Currency',
            'Total Amount',
            'Paid Amount',
            'Outstanding Balance',
            'Status',
        ]);

        $query = $this->buildInvoiceReportQuery($filters, $dateFrom, $dateTo)
            ->with(['student:id,admission_number,first_name,last_name,deleted_at', 'program:id,code,name'])
            ->orderByDesc('id');

        $query->chunkById(500, function ($rows) use ($out) {
            foreach ($rows as $inv) {
                $stuName = $inv->student_name_snapshot ?: ($inv->student ? trim($inv->student->first_name.' '.$inv->student->last_name) : 'Archived Student');
                $adm = $inv->admission_number_snapshot ?: ($inv->student?->admission_number ?? 'N/A');
                $prog = $inv->program_name_snapshot ?: ($inv->program ? "{$inv->program->code} — {$inv->program->name}" : 'N/A');
                $bal = $inv->status === 'cancelled'
                    ? '0.00'
                    : Money::maxZero(Money::sub($inv->amount ?? '0.00', $inv->amount_paid ?? '0.00'));

                $this->writeSafeCsvRow($out, [
                    $inv->invoice_number ?: "INV-{$inv->id}",
                    $inv->issue_date?->format('Y-m-d') ?? $inv->created_at?->format('Y-m-d'),
                    $inv->due_date?->format('Y-m-d'),
                    $adm,
                    $stuName,
                    $prog,
                    $inv->description,
                    $inv->currency ?: $this->defaultCurrency(),
                    Money::fromDecimalString($inv->amount ?? '0.00'),
                    Money::fromDecimalString($inv->amount_paid ?? '0.00'),
                    $bal,
                    $inv->canonicalStatus()->label(),
                ]);
            }
        });
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writePaymentsCsv($out, array $filters, ?string $dateFrom, ?string $dateTo): void
    {
        $this->writeSafeCsvRow($out, [
            'Receipt #',
            'Payment Date',
            'Admission #',
            'Student Name',
            'Method',
            'Provider',
            'External Reference',
            'Description',
            'Currency',
            'Amount',
            'Allocated',
            'Unallocated',
            'Verification Status',
            'Status',
            'Recorded By',
        ]);

        $query = $this->buildPaymentReportQuery($filters, $dateFrom, $dateTo)
            ->with(['student:id,admission_number,first_name,last_name,deleted_at', 'processor:id,name', 'creator:id,name'])
            ->orderByDesc('id');

        $query->chunkById(500, function ($rows) use ($out) {
            foreach ($rows as $pmt) {
                $stuName = $pmt->student_name_snapshot ?: ($pmt->student ? trim($pmt->student->first_name.' '.$pmt->student->last_name) : 'Student');
                $adm = $pmt->admission_number_snapshot ?: ($pmt->student?->admission_number ?? 'N/A');
                $methodStr = (string) ($pmt->payment_method ?: 'cash');

                $amtStr = Money::fromDecimalString($pmt->amount ?? '0.00');
                $allocStr = Money::fromDecimalString($pmt->allocated_amount ?? '0.00');
                if (Money::compare($allocStr, '0.00') === 0 && $pmt->invoice_id && (string) $pmt->status === 'completed') {
                    $allocStr = $amtStr;
                }
                $unallocStr = $pmt->unallocated_amount !== null
                    ? Money::maxZero($pmt->unallocated_amount)
                    : Money::maxZero(Money::sub($amtStr, $allocStr));

                $this->writeSafeCsvRow($out, [
                    $pmt->receipt_number ?: "RCP-{$pmt->id}",
                    $pmt->payment_date?->format('Y-m-d'),
                    $adm,
                    $stuName,
                    PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst($methodStr),
                    $this->providerLabel($this->resolveProviderKey($pmt->provider, $methodStr)),
                    $pmt->external_reference ?: $pmt->reference_number,
                    $pmt->description ?: '',
                    $pmt->currency ?: $this->defaultCurrency(),
                    $amtStr,
                    $allocStr,
                    $unallocStr,
                    PaymentVerificationStatus::labelFor($pmt->verification_status),
                    PaymentStatus::tryFrom((string) $pmt->status)?->label() ?? ucfirst((string) $pmt->status),
                    $pmt->processor?->name ?? $pmt->creator?->name ?? 'System',
                ]);
            }
        });
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeAllocationsCsv($out, array $filters, ?string $dateFrom, ?string $dateTo): void
    {
        $this->writeSafeCsvRow($out, [
            'Allocation Date',
            'Receipt #',
            'Payment Method',
            'Invoice #',
            'Admission #',
            'Student Name',
            'Allocated Amount',
            'Payment Total',
            'Payment Remaining Unallocated',
            'Allocated By',
        ]);

        $query = $this->buildAllocationReportQuery($filters, $dateFrom, $dateTo)
            ->with([
                'payment:id,receipt_number,payment_method,amount,unallocated_amount',
                'invoice:id,invoice_number',
                'student:id,admission_number,first_name,last_name,deleted_at',
                'allocator:id,name',
            ])
            ->orderByDesc('id');

        $query->chunkById(500, function ($rows) use ($out) {
            foreach ($rows as $alloc) {
                $stu = $alloc->student;
                $pmt = $alloc->payment;
                $methodStr = (string) ($pmt?->payment_method ?? 'cash');

                $this->writeSafeCsvRow($out, [
                    $alloc->allocated_at?->format('Y-m-d H:i:s') ?? $alloc->created_at?->format('Y-m-d H:i:s'),
                    $pmt?->receipt_number ?? "PMT-{$alloc->payment_id}",
                    PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst($methodStr),
                    $alloc->invoice?->invoice_number ?? "INV-{$alloc->invoice_id}",
                    $stu?->admission_number ?? 'N/A',
                    $stu ? trim($stu->first_name.' '.$stu->last_name) : 'Archived Student',
                    Money::fromDecimalString($alloc->amount ?? '0.00'),
                    Money::fromDecimalString($pmt?->amount ?? '0.00'),
                    Money::maxZero($pmt?->unallocated_amount ?? '0.00'),
                    $alloc->allocator?->name ?? 'System',
                ]);
            }
        });
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeReconciliationCsv($out, array $filters): void
    {
        $this->writeSafeCsvRow($out, [
            'Source',
            'Transaction Date',
            'Reference',
            'Description',
            'Currency',
            'Amount',
            'Reconciliation Status',
            'Admission #',
            'Student Name',
            'Linked Receipt #',
            'Resolution Notes',
        ]);

        $source = strtolower(trim((string) ($filters['source'] ?? 'all')));
        $reconFilter = strtolower(trim((string) ($filters['reconciliation_status'] ?? ($filters['status'] ?? 'all'))));
        $search = trim((string) ($filters['search'] ?? ''));
        $dateFrom = ! empty($filters['date_from']) ? (string) $filters['date_from'] : null;
        $dateTo = ! empty($filters['date_to']) ? (string) $filters['date_to'] : null;
        $bankImportId = ! empty($filters['bank_import_id']) ? (int) $filters['bank_import_id'] : null;

        if ($source === 'all' || $source === 'mpesa') {
            $mQuery = MpesaTransaction::query()
                ->with(['student:id,admission_number,first_name,last_name,deleted_at', 'payment:id,receipt_number'])
                ->orderByDesc('id');
            if ($reconFilter !== '' && $reconFilter !== 'all') {
                if ($reconFilter === 'action_required') {
                    $mQuery->whereIn('reconciliation_status', ['pending', 'unmatched', 'duplicate', 'amount_mismatch', 'reference_mismatch', 'conflict']);
                } else {
                    $mQuery->where('reconciliation_status', $reconFilter);
                }
            }
            if ($dateFrom) {
                $mQuery->whereDate('created_at', '>=', $dateFrom);
            }
            if ($dateTo) {
                $mQuery->whereDate('created_at', '<=', $dateTo);
            }
            if ($search !== '') {
                $mQuery->where(function ($q) use ($search) {
                    $q->where('mpesa_receipt_number', 'like', "%{$search}%")
                        ->orWhere('checkout_request_id', 'like', "%{$search}%")
                        ->orWhere('account_reference', 'like', "%{$search}%")
                        ->orWhere('phone_number', 'like', "%{$search}%");
                });
            }
            $mQuery->chunkById(500, function ($rows) use ($out) {
                foreach ($rows as $tx) {
                    $stu = $tx->student;
                    $this->writeSafeCsvRow($out, [
                        'M-Pesa',
                        $tx->transaction_time?->format('Y-m-d') ?? $tx->created_at?->format('Y-m-d'),
                        $tx->mpesa_receipt_number ?: ($tx->checkout_request_id ?: "MPESA-{$tx->id}"),
                        $tx->account_reference ?: ($tx->result_desc ?: ''),
                        $tx->currency ?: $this->defaultCurrency(),
                        Money::fromDecimalString($tx->amount ?? '0.00'),
                        (string) ($tx->reconciliation_status ?: 'pending'),
                        $stu?->admission_number ?? 'N/A',
                        $stu ? trim($stu->first_name.' '.$stu->last_name) : 'Unmatched',
                        $tx->payment?->receipt_number ?? '',
                        $tx->resolution_notes ?: ($tx->result_desc ?: ''),
                    ]);
                }
            });
        }

        if ($source === 'all' || $source === 'bank') {
            $bQuery = BankStatementLine::query()
                ->with(['statementImport:id,bank_name', 'matchedStudent:id,admission_number,first_name,last_name,deleted_at', 'matchedPayment:id,receipt_number'])
                ->orderByDesc('id');
            if ($bankImportId) {
                $bQuery->where('bank_statement_import_id', $bankImportId);
            }
            if ($reconFilter !== '' && $reconFilter !== 'all') {
                if ($reconFilter === 'action_required') {
                    $bQuery->whereNotIn('reconciliation_status', ['reconciled', 'ignored']);
                } else {
                    $bQuery->where('reconciliation_status', $reconFilter);
                }
            }
            if ($dateFrom) {
                $bQuery->whereDate('transaction_date', '>=', $dateFrom);
            }
            if ($dateTo) {
                $bQuery->whereDate('transaction_date', '<=', $dateTo);
            }
            if ($search !== '') {
                $bQuery->where(function ($q) use ($search) {
                    $q->where('bank_reference', 'like', "%{$search}%")
                        ->orWhere('narration', 'like', "%{$search}%")
                        ->orWhere('extracted_reference', 'like', "%{$search}%")
                        ->orWhere('payer_name', 'like', "%{$search}%");
                });
            }
            $bQuery->chunkById(500, function ($rows) use ($out) {
                foreach ($rows as $line) {
                    $stu = $line->matchedStudent;
                    $this->writeSafeCsvRow($out, [
                        'Bank Statement',
                        $line->transaction_date?->format('Y-m-d'),
                        $line->bank_reference ?: "LINE-{$line->id}",
                        $line->narration ?: '',
                        $line->currency ?: $this->defaultCurrency(),
                        Money::fromDecimalString($line->credit_amount ?? '0.00'),
                        (string) ($line->reconciliation_status ?: 'unmatched'),
                        $stu?->admission_number ?? 'N/A',
                        $stu ? trim($stu->first_name.' '.$stu->last_name) : ($line->payer_name ?: 'Unmatched'),
                        $line->matchedPayment?->receipt_number ?? '',
                        $line->resolution_notes ?: '',
                    ]);
                }
            });
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $filters
     */
    private function writeStatementCsv($out, array $filters): void
    {
        $stmt = $this->getStudentStatementReport((int) $filters['student_profile_id'], $filters);
        $stu = $stmt['student'];
        $bal = $stmt['balance_summary'];
        $per = $stmt['period_summary'];

        $this->writeSafeCsvRow($out, ['Student Name', $stu['full_name'] ?? 'Student', 'Admission #', $stu['admission_number'] ?? 'N/A']);
        $this->writeSafeCsvRow($out, ['Opening Balance', Money::fromDecimalString($per['opening_balance'] ?? '0.00'), 'Closing Balance', Money::fromDecimalString($per['closing_balance'] ?? '0.00')]);
        $this->writeSafeCsvRow($out, ['Total Billed', Money::fromDecimalString($bal['total_billed'] ?? '0.00'), 'Total Paid', Money::fromDecimalString($bal['total_paid'] ?? '0.00')]);
        $this->writeSafeCsvRow($out, []);
        $this->writeSafeCsvRow($out, [
            'Date',
            'Type',
            'Reference',
            'Description',
            'Debit (Charge)',
            'Credit (Payment)',
            'Running Balance',
            'Direction',
            'Status',
        ]);

        foreach ($stmt['entries'] as $entry) {
            $this->writeSafeCsvRow($out, [
                $entry['transaction_date'],
                $entry['transaction_type_label'],
                $entry['reference_number'],
                $entry['description'],
                Money::fromDecimalString($entry['charge_amount'] ?? '0.00'),
                Money::fromDecimalString($entry['credit_amount'] ?? '0.00'),
                Money::fromDecimalString($entry['running_balance_abs'] ?? '0.00'),
                $entry['running_balance_direction'] ?? 'DR',
                $entry['status_label'] ?? $entry['status'],
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildInvoiceReportQuery(array $filters, ?string $dateFrom, ?string $dateTo)
    {
        $query = Invoice::query();

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }
        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->where(function ($q) use ($programId) {
                $q->where('program_id', $programId)
                    ->orWhereHas('student', fn ($sq) => $sq->withTrashed()->where('program_id', $programId));
            });
        }
        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->statusFilter((string) $filters['status']);
        }
        if (filter_var($filters['overdue_only'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->where(function ($q) {
                $q->where('status', 'overdue')
                    ->orWhere(function ($oq) {
                        $oq->whereNotIn('status', ['draft', 'paid', 'cancelled'])
                            ->whereDate('due_date', '<', now()->toDateString());
                    });
            });
        }
        if ($dateFrom !== null) {
            $query->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '<=', $dateTo);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildPaymentReportQuery(array $filters, ?string $dateFrom, ?string $dateTo)
    {
        $query = Payment::query();
        $statusFilter = (string) ($filters['status'] ?? PaymentStatus::COMPLETED->value);
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('receipt_number', 'like', "%{$term}%")
                    ->orWhere('reference_number', 'like', "%{$term}%")
                    ->orWhere('external_reference', 'like', "%{$term}%")
                    ->orWhere('student_name_snapshot', 'like', "%{$term}%")
                    ->orWhere('admission_number_snapshot', 'like', "%{$term}%");
            });
        }
        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->whereHas('student', fn ($sq) => $sq->withTrashed()->where('program_id', $programId));
        }
        if (! empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $query->where('payment_method', (string) $filters['payment_method']);
        }
        if (! empty($filters['provider']) && $filters['provider'] !== 'all') {
            $this->applyProviderFilter($query, (string) $filters['provider']);
        }
        if (! empty($filters['verification_status']) && $filters['verification_status'] !== 'all') {
            $query->where('verification_status', (string) $filters['verification_status']);
        }
        if (! empty($filters['reconciliation_status']) && $filters['reconciliation_status'] !== 'all') {
            $rec = (string) $filters['reconciliation_status'];
            if ($rec === 'reconciled') {
                $query->whereNotNull('reconciled_at');
            } elseif ($rec === 'unreconciled') {
                $query->whereNull('reconciled_at');
            }
        }
        if (! empty($filters['allocation_status']) && $filters['allocation_status'] !== 'all') {
            $allocState = (string) $filters['allocation_status'];
            if ($allocState === 'unallocated') {
                $query->where('status', PaymentStatus::COMPLETED->value)->where('allocated_amount', '<=', 0)->where('amount', '>', 0);
            } elseif ($allocState === 'partial') {
                $query->where('status', PaymentStatus::COMPLETED->value)->where('allocated_amount', '>', 0)->where('unallocated_amount', '>', 0);
            } elseif ($allocState === 'allocated') {
                $query->where('status', PaymentStatus::COMPLETED->value)->where('unallocated_amount', '<=', 0)->where('allocated_amount', '>', 0);
            }
        }
        if ($dateFrom !== null) {
            $query->whereDate('payment_date', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate('payment_date', '<=', $dateTo);
        }

        return $query;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildAllocationReportQuery(array $filters, ?string $dateFrom, ?string $dateTo)
    {
        $query = PaymentAllocation::query()
            ->whereHas('payment', fn ($q) => $q->where('status', PaymentStatus::COMPLETED->value))
            ->whereHas('invoice', fn ($q) => $q->whereNotIn('status', ['draft', 'cancelled']));

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->whereHas('payment', fn ($pq) => $pq->where('receipt_number', 'like', "%{$term}%")->orWhere('external_reference', 'like', "%{$term}%"))
                    ->orWhereHas('invoice', fn ($iq) => $iq->where('invoice_number', 'like', "%{$term}%"))
                    ->orWhereHas('student', fn ($sq) => $sq->withTrashed()->where('admission_number', 'like', "%{$term}%")->orWhere('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%"));
            });
        }
        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->whereHas('invoice', fn ($iq) => $iq->where('program_id', $programId));
        }
        if (! empty($filters['academic_year_id'])) {
            $ayId = (int) $filters['academic_year_id'];
            $query->whereHas('invoice', fn ($iq) => $iq->where('academic_year_id', $ayId));
        }
        if (! empty($filters['semester_id'])) {
            $semId = (int) $filters['semester_id'];
            $query->whereHas('invoice', fn ($iq) => $iq->where('semester_id', $semId));
        }
        if (! empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $method = (string) $filters['payment_method'];
            $query->whereHas('payment', fn ($pq) => $pq->where('payment_method', $method));
        }
        if (! empty($filters['allocation_state']) && $filters['allocation_state'] !== 'all') {
            $state = (string) $filters['allocation_state'];
            if ($state === 'partial') {
                $query->whereHas('payment', fn ($pq) => $pq->where('unallocated_amount', '>', 0));
            } elseif ($state === 'allocated') {
                $query->whereHas('payment', fn ($pq) => $pq->where('unallocated_amount', '<=', 0));
            }
        }
        if ($dateFrom !== null) {
            $query->whereDate('allocated_at', '>=', $dateFrom);
        }
        if ($dateTo !== null) {
            $query->whereDate('allocated_at', '<=', $dateTo);
        }

        return $query;
    }

    private function applyProviderFilter($query, string $providerFilter): void
    {
        if ($providerFilter === 'manual') {
            $query->where(fn ($q) => $q->whereNull('provider')->orWhere('provider', 'manual'));
        } else {
            $query->where('provider', $providerFilter);
        }
    }

    private function applyProviderFilterOnJoinedPayments($query, string $providerFilter): void
    {
        if ($providerFilter === 'manual') {
            $query->where(fn ($q) => $q->whereNull('payments.provider')->orWhere('payments.provider', 'manual'));
        } else {
            $query->where('payments.provider', $providerFilter);
        }
    }

    private function accumulatePaymentBuckets(
        Payment $pmt,
        string $amt,
        array &$byMethod,
        array &$byProvider,
        array &$monthlyBuckets
    ): void {
        $methodStr = (string) ($pmt->payment_method ?: 'cash');
        $provStr = $this->resolveProviderKey($pmt->provider, $methodStr);
        $monthKey = $pmt->payment_date?->format('Y-m') ?? $pmt->created_at?->format('Y-m') ?? now()->format('Y-m');

        $this->incrementMethodBucket($byMethod, $methodStr, $amt);
        $this->incrementProviderBucket($byProvider, $provStr, $amt);
        $this->incrementMonthBucket($monthlyBuckets, $monthKey, $amt);
    }

    private function incrementMethodBucket(array &$byMethod, string $methodStr, string $amt): void
    {
        if (! isset($byMethod[$methodStr])) {
            $byMethod[$methodStr] = [
                'method' => $methodStr,
                'label' => PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst(str_replace('_', ' ', $methodStr)),
                'count' => 0,
                'total' => '0.00',
            ];
        }
        $byMethod[$methodStr]['count']++;
        $byMethod[$methodStr]['total'] = Money::add($byMethod[$methodStr]['total'], $amt);
    }

    private function incrementProviderBucket(array &$byProvider, string $provStr, string $amt): void
    {
        if (! isset($byProvider[$provStr])) {
            $byProvider[$provStr] = [
                'provider' => $provStr,
                'label' => $this->providerLabel($provStr),
                'count' => 0,
                'total' => '0.00',
            ];
        }
        $byProvider[$provStr]['count']++;
        $byProvider[$provStr]['total'] = Money::add($byProvider[$provStr]['total'], $amt);
    }

    private function incrementMonthBucket(array &$monthlyBuckets, string $monthKey, string $amt): void
    {
        if (! isset($monthlyBuckets[$monthKey])) {
            $monthlyBuckets[$monthKey] = [
                'month' => $monthKey,
                'count' => 0,
                'total' => '0.00',
            ];
        }
        $monthlyBuckets[$monthKey]['count']++;
        $monthlyBuckets[$monthKey]['total'] = Money::add($monthlyBuckets[$monthKey]['total'], $amt);
    }

    private function resolveProviderKey(?string $provider, string $methodStr): string
    {
        if ($provider !== null && trim($provider) !== '') {
            return trim($provider);
        }

        return match ($methodStr) {
            PaymentMethod::MPESA_STK->value => 'mpesa_stk',
            PaymentMethod::MPESA_C2B->value => 'mpesa_c2b',
            default => 'manual',
        };
    }

    private function providerLabel(string $providerKey): string
    {
        return match ($providerKey) {
            'mpesa_stk' => 'M-Pesa STK Push',
            'mpesa_c2b' => 'M-Pesa Paybill (C2B)',
            'bank_csv' => 'Bank CSV Reconciled',
            'manual' => 'Manual / Finance Desk',
            default => ucfirst(str_replace('_', ' ', $providerKey)),
        };
    }

    private function normalizeDate(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return substr(trim((string) $value), 0, 10);
    }

    private function assertValidDateRange(?string $dateFrom, ?string $dateTo): void
    {
        if ($dateFrom !== null && $dateTo !== null && $dateFrom > $dateTo) {
            throw ValidationException::withMessages([
                'date_to' => 'End date must be on or after start date.',
            ]);
        }
    }
}
