<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\FeeType;
use App\Enums\InvoiceStatus;
use App\Enums\StudentAccountStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\FeeStructure;
use App\Models\Invoice;
use App\Models\InvoiceFeeLock;
use App\Models\InvoiceItem;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\User;
use App\Support\Money;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentInvoiceService
{
    public function __construct(
        private AuditService $auditService,
        private StudentAccountService $accountService,
        private StudentLedgerService $ledgerService
    ) {}

    /**
     * Paginated list of institutional student invoices with KPI stats.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, mixed>, currency: string}
     */
    public function list(array $filters, User $viewer): array
    {
        $query = Invoice::query()
            ->with([
                'student:id,user_id,admission_number,first_name,last_name,program_id,intake_id,status,deleted_at',
                'studentAccount:id,student_profile_id,account_number,status,currency',
                'program:id,code,name,level',
                'academicYear:id,code,name,is_current',
                'semester:id,academic_year_id,code,name,is_current',
                'feeStructure:id,code,name,type,deleted_at',
                'creator:id,name,username',
                'issuer:id,name,username',
                'canceller:id,name,username',
            ])
            ->withCount([
                'items',
                'payments as payments_count' => fn ($q) => $q->where('status', 'completed'),
            ]);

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

        if (! empty($filters['invoice_number'])) {
            $invNo = trim((string) $filters['invoice_number']);
            $query->where('invoice_number', 'like', "%{$invNo}%");
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }

        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->where(function ($q) use ($programId) {
                $q->where('program_id', $programId)
                    ->orWhereHas('student', fn ($sq) => $sq->where('program_id', $programId));
            });
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->statusFilter((string) $filters['status']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '>=', (string) $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate(DB::raw('COALESCE(issue_date, DATE(created_at))'), '<=', (string) $filters['date_to']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->orderByDesc('id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $this->getStats(),
            'currency' => $this->defaultCurrency(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getStats(): array
    {
        $all = Invoice::query()->select(['id', 'status', 'amount', 'amount_paid', 'balance', 'due_date'])->get();

        $draft = 0;
        $issued = 0;
        $partiallyPaid = 0;
        $paid = 0;
        $overdue = 0;
        $cancelled = 0;
        $totalInvoiced = '0.00';
        $totalOutstanding = '0.00';
        $totalOverdue = '0.00';

        $today = now()->startOfDay();

        foreach ($all as $inv) {
            $canonical = $inv->canonicalStatus();
            $amount = Money::fromDecimalString($inv->amount ?? '0.00');
            $paidAmt = Money::fromDecimalString($inv->amount_paid ?? '0.00');
            $rem = Money::maxZero(Money::sub($amount, $paidAmt));

            match ($canonical) {
                InvoiceStatus::DRAFT => $draft++,
                InvoiceStatus::ISSUED => $issued++,
                InvoiceStatus::PARTIALLY_PAID => $partiallyPaid++,
                InvoiceStatus::PAID => $paid++,
                InvoiceStatus::OVERDUE => $overdue++,
                InvoiceStatus::CANCELLED => $cancelled++,
            };

            if (! in_array($canonical, [InvoiceStatus::DRAFT, InvoiceStatus::CANCELLED], true)) {
                $totalInvoiced = Money::add($totalInvoiced, $amount);
                $totalOutstanding = Money::add($totalOutstanding, $rem);

                $isDue = $canonical === InvoiceStatus::OVERDUE
                    || ($inv->due_date && $inv->due_date->lt($today) && Money::isPositive($rem));
                if ($isDue) {
                    $totalOverdue = Money::add($totalOverdue, $rem);
                }
            }
        }

        return [
            'total' => $all->count(),
            'draft' => $draft,
            'issued' => $issued,
            'partially_paid' => $partiallyPaid,
            'paid' => $paid,
            'overdue' => $overdue,
            'cancelled' => $cancelled,
            'total_invoiced' => Money::toFloat($totalInvoiced),
            'total_outstanding' => Money::toFloat($totalOutstanding),
            'total_overdue' => Money::toFloat($totalOverdue),
        ];
    }

    /**
     * Lookups for invoice generation modal and directory filters (PII-safe).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getGenerationLookups(array $filters = []): array
    {
        $currency = $this->defaultCurrency();

        $programs = Program::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'level']);
        $academicYears = AcademicYear::query()->where('is_active', true)->orderByDesc('is_current')->orderByDesc('start_date')->get(['id', 'code', 'name', 'is_current']);
        $semesters = Semester::query()->where('is_active', true)->orderByDesc('is_current')->orderByDesc('start_date')->get(['id', 'academic_year_id', 'code', 'name', 'is_current']);

        $feeQuery = FeeStructure::query()
            ->with(['program:id,code,name', 'academicYear:id,code,name', 'semester:id,academic_year_id,code,name', 'intake:id,academic_year_id,name'])
            ->where('is_active', true)
            ->orderByDesc('is_mandatory')
            ->orderBy('name');

        if (! empty($filters['program_id'])) {
            $pid = (int) $filters['program_id'];
            $feeQuery->where(fn ($q) => $q->whereNull('program_id')->orWhere('program_id', $pid));
        }
        if (! empty($filters['academic_year_id'])) {
            $ayId = (int) $filters['academic_year_id'];
            $feeQuery->where(fn ($q) => $q->whereNull('academic_year_id')->orWhere('academic_year_id', $ayId));
        }
        if (! empty($filters['semester_id'])) {
            $semId = (int) $filters['semester_id'];
            $feeQuery->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $semId));
        }

        $studentQuery = StudentProfile::query()
            ->with([
                'program:id,code,name',
                'studentAccount:id,student_profile_id,account_number,status,currency',
                'activeEnrollment',
                'activeEnrollment.academicYear:id,code,name',
                'activeEnrollment.semester:id,code,name',
            ])
            ->whereNotIn('status', [StudentStatus::WITHDRAWN->value, StudentStatus::SUSPENDED->value, StudentStatus::GRADUATED->value])
            ->orderByDesc('id');

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $studentQuery->where(function ($q) use ($term) {
                $q->where('admission_number', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%");
            });
        }

        if (! empty($filters['student_program_id'])) {
            $studentQuery->where('program_id', (int) $filters['student_program_id']);
        }

        $students = $studentQuery->limit(80)->get()->map(function (StudentProfile $student) {
            return [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim($student->first_name.' '.$student->last_name),
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
                'program_id' => $student->program_id,
                'program' => $student->program ? [
                    'id' => $student->program->id,
                    'code' => $student->program->code,
                    'name' => $student->program->name,
                ] : null,
                'has_account' => $student->studentAccount !== null,
                'account_id' => $student->studentAccount?->id,
                'account_number' => $student->studentAccount?->account_number,
                'account_status' => $student->studentAccount?->status instanceof \BackedEnum
                    ? $student->studentAccount->status->value
                    : ($student->studentAccount?->status ?? null),
                'active_enrollment' => $student->activeEnrollment ? [
                    'id' => $student->activeEnrollment->id,
                    'program_id' => $student->activeEnrollment->program_id,
                    'academic_year_id' => $student->activeEnrollment->academic_year_id,
                    'semester_id' => $student->activeEnrollment->semester_id,
                    'intake_id' => $student->activeEnrollment->intake_id,
                    'academic_year' => $student->activeEnrollment->academicYear?->name,
                    'semester' => $student->activeEnrollment->semester?->name,
                ] : null,
            ];
        })->values();

        return [
            'default_currency' => $currency,
            'programs' => $programs,
            'academic_years' => $academicYears,
            'semesters' => $semesters,
            'fee_structures' => $feeQuery->get()->map(fn (FeeStructure $fee) => [
                'id' => $fee->id,
                'code' => $fee->code,
                'name' => $fee->name,
                'type' => $fee->type instanceof FeeType ? $fee->type->value : (string) $fee->type,
                'type_label' => $fee->type instanceof FeeType ? $fee->type->label() : ucfirst((string) $fee->type),
                'amount' => round((float) $fee->amount, 2),
                'currency' => $fee->currency ?: $currency,
                'is_mandatory' => (bool) $fee->is_mandatory,
                'program_id' => $fee->program_id,
                'academic_year_id' => $fee->academic_year_id,
                'semester_id' => $fee->semester_id,
                'intake_id' => $fee->intake_id,
                'program_label' => $fee->program ? "{$fee->program->code} — {$fee->program->name}" : 'All Programs',
                'period_label' => trim(($fee->academicYear?->name ?? 'Any Year').($fee->semester ? " · {$fee->semester->name}" : '')),
            ])->values(),
            'students' => $students,
        ];
    }

    /**
     * Preview applicable fees & decimal totals for a student before invoice generation.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function previewForStudent(array $data): array
    {
        $student = StudentProfile::whereNull('deleted_at')->find((int) ($data['student_profile_id'] ?? 0));
        if (! $student) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Selected student profile was not found.',
            ]);
        }

        $context = $this->resolveAndValidateStudentPeriodContext($student, $data, lockRows: false);
        $structures = $this->resolveApplicableStructures(
            $context['program']->id,
            $context['academic_year']->id,
            $context['semester']?->id,
            $context['enrollment']->intake_id ?? $student->intake_id,
            $data['fee_structure_ids'] ?? [],
            (bool) ($data['include_optional'] ?? false)
        );

        $lineItems = [];
        $subtotal = '0.00';
        $quantities = $data['quantities'] ?? [];

        foreach ($structures as $structure) {
            $qty = max(1, (int) ($quantities[$structure->id] ?? 1));
            $unitAmt = Money::fromDecimalString($structure->amount);
            $lineTotal = Money::mul($unitAmt, $qty);
            $scopeKey = $this->resolveFeePeriodScopeKey($structure, $context['academic_year']->id, $context['semester']?->id);
            $alreadyCharged = InvoiceFeeLock::where('student_profile_id', $student->id)
                ->where('fee_structure_id', $structure->id)
                ->where('period_scope_key', $scopeKey)
                ->exists();

            $subtotal = Money::add($subtotal, $lineTotal);
            $typeVal = $structure->type instanceof FeeType ? $structure->type->value : (string) $structure->type;

            $lineItems[] = [
                'fee_structure_id' => $structure->id,
                'code' => $structure->code,
                'description' => $structure->name,
                'category' => $typeVal,
                'category_label' => FeeType::tryFrom($typeVal)?->label() ?? ucfirst($typeVal),
                'is_mandatory' => (bool) $structure->is_mandatory,
                'quantity' => $qty,
                'unit_amount' => Money::toFloat($unitAmt),
                'total_amount' => Money::toFloat($lineTotal),
                'already_charged' => $alreadyCharged,
                'period_scope_key' => $scopeKey,
            ];
        }

        $discountStr = Money::maxZero($data['discount_amount'] ?? '0.00');
        $effectiveDiscount = Money::compare($discountStr, $subtotal) > 0 ? $subtotal : $discountStr;
        $netTotal = Money::maxZero(Money::sub($subtotal, $effectiveDiscount));

        return [
            'student' => [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim($student->first_name.' '.$student->last_name),
            ],
            'account' => [
                'id' => $context['account']->id,
                'account_number' => $context['account']->account_number,
                'status' => $context['account']->status instanceof \BackedEnum
                    ? $context['account']->status->value
                    : (string) $context['account']->status,
                'currency' => $context['account']->currency ?: $this->defaultCurrency(),
            ],
            'enrollment' => [
                'id' => $context['enrollment']->id,
                'program_id' => $context['program']->id,
                'program_label' => "{$context['program']->code} — {$context['program']->name}",
                'academic_year_id' => $context['academic_year']->id,
                'academic_year_label' => $context['academic_year']->name,
                'semester_id' => $context['semester']?->id,
                'semester_label' => $context['semester']?->name,
            ],
            'items' => $lineItems,
            'subtotal' => Money::toFloat($subtotal),
            'discount_amount' => Money::toFloat($effectiveDiscount),
            'total_amount' => Money::toFloat($netTotal),
            'currency' => $context['currency'],
            'has_duplicate_conflicts' => collect($lineItems)->contains(fn (array $i) => $i['already_charged']),
        ];
    }

    /**
     * Atomically generate a student invoice (draft or issued) from active fee structures.
     *
     * @param  array<string, mixed>  $data
     */
    public function generateInvoice(array $data, User $actor): Invoice
    {
        try {
            return DB::transaction(function () use ($data, $actor) {
                $student = StudentProfile::whereNull('deleted_at')
                    ->whereKey((int) ($data['student_profile_id'] ?? 0))
                    ->lockForUpdate()
                    ->first();

                if (! $student) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Invalid or deleted student profile selected.',
                    ]);
                }

                $context = $this->resolveAndValidateStudentPeriodContext($student, $data, lockRows: true);
                $isAdditionalCharge = ! empty($data['is_additional_charge']);
                $adjustmentReason = isset($data['adjustment_reason']) ? trim((string) $data['adjustment_reason']) : '';

                if ($isAdditionalCharge) {
                    if (! $actor->hasPermission('finance.perform_adjustments') && ! $actor->isSuperAdmin()) {
                        abort(403, 'You are not authorized to issue additional/override fee charges.');
                    }
                    if ($adjustmentReason === '') {
                        throw ValidationException::withMessages([
                            'adjustment_reason' => 'An audit reason is required when authorizing an additional fee charge.',
                        ]);
                    }
                }

                $structures = $this->resolveApplicableStructures(
                    $context['program']->id,
                    $context['academic_year']->id,
                    $context['semester']?->id,
                    $context['enrollment']->intake_id ?? $student->intake_id,
                    $data['fee_structure_ids'] ?? [],
                    (bool) ($data['include_optional'] ?? false),
                    lockRows: true
                );

                if ($structures->isEmpty()) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => 'No active applicable fee structures matched this student and academic period.',
                    ]);
                }

                $lineSpecs = $this->prepareValidatedLineItems(
                    $student,
                    $structures,
                    $context['academic_year']->id,
                    $context['semester']?->id,
                    $data['quantities'] ?? [],
                    $isAdditionalCharge,
                    $context['currency']
                );

                $subtotal = $lineSpecs['subtotal'];
                $discount = $this->validateDiscount($data['discount_amount'] ?? '0.00', $subtotal, $adjustmentReason, $actor);
                $netTotal = Money::maxZero(Money::sub($subtotal, $discount));

                if (! Money::isPositive($netTotal) && ! Money::isPositive($subtotal)) {
                    throw ValidationException::withMessages([
                        'amount' => 'Generated invoice total must be a positive monetary amount.',
                    ]);
                }

                $issueDate = ! empty($data['issue_date'])
                    ? Carbon::parse((string) $data['issue_date'])->toDateString()
                    : now()->toDateString();

                $dueDate = ! empty($data['due_date'])
                    ? Carbon::parse((string) $data['due_date'])->toDateString()
                    : null;

                if ($dueDate !== null && $dueDate < $issueDate) {
                    throw ValidationException::withMessages([
                        'due_date' => 'Invoice due date must be on or after the issue date.',
                    ]);
                }

                $saveAsDraft = ! empty($data['save_as_draft']);
                $status = $saveAsDraft ? InvoiceStatus::DRAFT : InvoiceStatus::ISSUED;
                $primaryStructure = $structures->count() === 1 ? $structures->first() : null;

                $defaultDesc = $structures->count() === 1
                    ? $structures->first()->name
                    : trim($context['program']->code.' — '.($context['semester']?->name ?? $context['academic_year']->name).' Fee Invoice');

                $invoiceNumber = $this->generateUniqueInvoiceNumber();

                $invoice = Invoice::create([
                    'invoice_number' => $invoiceNumber,
                    'student_account_id' => $context['account']->id,
                    'student_profile_id' => $student->id,
                    'program_id' => $context['program']->id,
                    'student_enrollment_id' => $context['enrollment']->id,
                    'fee_structure_id' => $primaryStructure?->id,
                    'academic_year_id' => $context['academic_year']->id,
                    'semester_id' => $context['semester']?->id ?? $this->resolveFallbackSemesterId($context['academic_year']->id),
                    'description' => ! empty($data['description']) ? trim((string) $data['description']) : $defaultDesc,
                    'issue_date' => $issueDate,
                    'due_date' => $dueDate,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discount,
                    'amount' => $netTotal,
                    'amount_paid' => '0.00',
                    'balance' => $status === InvoiceStatus::CANCELLED ? '0.00' : $netTotal,
                    'currency' => $context['currency'],
                    'status' => $status->value,
                    'is_additional_charge' => $isAdditionalCharge,
                    'adjustment_reason' => $adjustmentReason !== '' ? $adjustmentReason : null,
                    'notes' => ! empty($data['notes']) ? trim((string) $data['notes']) : null,
                    'student_name_snapshot' => trim($student->first_name.' '.$student->last_name),
                    'admission_number_snapshot' => $student->admission_number,
                    'program_name_snapshot' => "{$context['program']->code} — {$context['program']->name}",
                    'academic_year_name_snapshot' => $context['academic_year']->name,
                    'semester_name_snapshot' => $context['semester']?->name,
                    'created_by' => $actor->id,
                    'issued_by' => $saveAsDraft ? null : $actor->id,
                    'issued_at' => $saveAsDraft ? null : now(),
                    'updated_by' => $actor->id,
                ]);

                $this->persistItemsAndLocks($invoice, $lineSpecs['items'], $student->id, $context['academic_year']->id, $context['semester']?->id, $isAdditionalCharge);

                if ($status === InvoiceStatus::ISSUED) {
                    $this->ledgerService->recalculateAccount($student->id);
                    $this->notifyStudentIssued($invoice);
                }

                $this->auditService->log(
                    $saveAsDraft ? 'invoice_draft_created' : 'invoice_issued',
                    $invoice,
                    null,
                    $invoice->fresh('items')->toArray(),
                    ($saveAsDraft ? 'Created draft invoice ' : 'Generated and issued invoice ')
                        ."{$invoice->invoice_number} ({$invoice->currency} {$netTotal}) for {$student->admission_number}"
                );

                return $this->loadFullRelations($invoice);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'fee_structure_ids' => 'Duplicate fee charge blocked by database uniqueness constraints. One or more selected fees were already billed for this period.',
            ]);
        }
    }

    /**
     * Batch invoice generation across selected or filter-matched eligible students.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function generateBulkInvoices(array $data, User $actor): array
    {
        $academicYearId = (int) ($data['academic_year_id'] ?? 0);
        $semesterId = ! empty($data['semester_id']) ? (int) $data['semester_id'] : null;
        $programId = ! empty($data['program_id']) ? (int) $data['program_id'] : null;
        $intakeId = ! empty($data['intake_id']) ? (int) $data['intake_id'] : null;

        $studentIds = array_values(array_unique(array_filter(array_map('intval', $data['student_profile_ids'] ?? []))));

        if (empty($studentIds)) {
            $enrollQuery = StudentEnrollment::query()
                ->where('academic_year_id', $academicYearId)
                ->where('status', EnrollmentStatus::ACTIVE->value);

            if ($programId) {
                $enrollQuery->where('program_id', $programId);
            }
            if ($semesterId) {
                $enrollQuery->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $semesterId));
            }
            if ($intakeId) {
                $enrollQuery->where('intake_id', $intakeId);
            }

            $studentIds = $enrollQuery->pluck('student_profile_id')->unique()->values()->all();
        }

        if (empty($studentIds)) {
            throw ValidationException::withMessages([
                'student_profile_ids' => 'No eligible actively enrolled students match the selected program and academic period criteria.',
            ]);
        }

        $created = [];
        $skipped = [];

        foreach ($studentIds as $studentId) {
            try {
                $inv = $this->generateInvoice(array_merge($data, [
                    'student_profile_id' => $studentId,
                ]), $actor);

                $created[] = [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'student_profile_id' => $inv->student_profile_id,
                    'student_name' => $inv->student_name_snapshot,
                    'admission_number' => $inv->admission_number_snapshot,
                    'amount' => Money::toFloat($inv->amount),
                ];
            } catch (ValidationException $e) {
                $student = StudentProfile::find($studentId);
                $messages = collect($e->errors())->flatten()->implode(' ');
                $skipped[] = [
                    'student_profile_id' => $studentId,
                    'admission_number' => $student?->admission_number ?? "#{$studentId}",
                    'full_name' => $student ? trim($student->first_name.' '.$student->last_name) : 'Unknown',
                    'reason' => $messages ?: 'Validation rejected invoice generation.',
                ];
            }
        }

        return [
            'created_count' => count($created),
            'skipped_count' => count($skipped),
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    /**
     * Load invoice details cleanly for Finance Staff or owning Student.
     *
     * @return array<string, mixed>
     */
    public function getInvoiceDetails(Invoice $invoice, User $viewer): array
    {
        $invoice = $this->loadFullRelations($invoice);
        $canSeeAudit = $viewer->isSuperAdmin() || $viewer->hasAnyPermission(['finance.view_all', 'finance.manage_invoices', 'audit.view']);

        $auditLogs = [];
        if ($canSeeAudit) {
            $auditLogs = AuditLog::with('user:id,name,username')
                ->where('auditable_type', Invoice::class)
                ->where('auditable_id', $invoice->id)
                ->latest('id')
                ->limit(40)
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

        return [
            'invoice' => $invoice,
            'audit_logs' => $auditLogs,
        ];
    }

    /**
     * Update an editable DRAFT invoice only.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateDraftInvoice(Invoice $invoice, array $data, User $actor): Invoice
    {
        try {
            return DB::transaction(function () use ($invoice, $data, $actor) {
                $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

                if (! $locked->canonicalStatus()->isModifiableDraft()) {
                    throw ValidationException::withMessages([
                        'status' => 'Only draft invoices can be edited. Issued, partially paid, paid, overdue, and cancelled invoices are locked.',
                    ]);
                }

                $oldValues = $locked->load('items')->toArray();

                $student = StudentProfile::whereNull('deleted_at')->whereKey($locked->student_profile_id)->lockForUpdate()->firstOrFail();
                $context = $this->resolveAndValidateStudentPeriodContext($student, [
                    'program_id' => $data['program_id'] ?? $locked->program_id,
                    'academic_year_id' => $data['academic_year_id'] ?? $locked->academic_year_id,
                    'semester_id' => array_key_exists('semester_id', $data) ? $data['semester_id'] : $locked->semester_id,
                ], lockRows: true);

                // Release current draft locks cleanly before re-validating updated line items
                InvoiceFeeLock::where('invoice_id', $locked->id)->delete();

                $feeIds = $data['fee_structure_ids'] ?? $locked->items->pluck('fee_structure_id')->filter()->values()->all();
                $structures = $this->resolveApplicableStructures(
                    $context['program']->id,
                    $context['academic_year']->id,
                    $context['semester']?->id,
                    $context['enrollment']->intake_id ?? $student->intake_id,
                    $feeIds,
                    false,
                    lockRows: true
                );

                if ($structures->isEmpty()) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => 'A draft invoice must include at least one active applicable fee structure.',
                    ]);
                }

                $isAdditionalCharge = array_key_exists('is_additional_charge', $data)
                    ? (bool) $data['is_additional_charge']
                    : (bool) $locked->is_additional_charge;

                $adjustmentReason = array_key_exists('adjustment_reason', $data)
                    ? trim((string) ($data['adjustment_reason'] ?? ''))
                    : (string) ($locked->adjustment_reason ?? '');

                $lineSpecs = $this->prepareValidatedLineItems(
                    $student,
                    $structures,
                    $context['academic_year']->id,
                    $context['semester']?->id,
                    $data['quantities'] ?? [],
                    $isAdditionalCharge,
                    $context['currency'],
                    $locked->id
                );

                $subtotal = $lineSpecs['subtotal'];
                $discount = $this->validateDiscount(
                    array_key_exists('discount_amount', $data) ? $data['discount_amount'] : $locked->discount_amount,
                    $subtotal,
                    $adjustmentReason,
                    $actor
                );
                $netTotal = Money::maxZero(Money::sub($subtotal, $discount));

                $issueDate = ! empty($data['issue_date'])
                    ? Carbon::parse((string) $data['issue_date'])->toDateString()
                    : ($locked->issue_date?->format('Y-m-d') ?? now()->toDateString());
                $dueDate = array_key_exists('due_date', $data)
                    ? (! empty($data['due_date']) ? Carbon::parse((string) $data['due_date'])->toDateString() : null)
                    : $locked->due_date?->format('Y-m-d');

                if ($dueDate !== null && $dueDate < $issueDate) {
                    throw ValidationException::withMessages([
                        'due_date' => 'Invoice due date must be on or after the issue date.',
                    ]);
                }

                InvoiceItem::where('invoice_id', $locked->id)->delete();

                $primaryStructure = $structures->count() === 1 ? $structures->first() : null;
                $locked->update([
                    'program_id' => $context['program']->id,
                    'student_enrollment_id' => $context['enrollment']->id,
                    'fee_structure_id' => $primaryStructure?->id,
                    'academic_year_id' => $context['academic_year']->id,
                    'semester_id' => $context['semester']?->id ?? $locked->semester_id,
                    'description' => ! empty($data['description']) ? trim((string) $data['description']) : $locked->description,
                    'issue_date' => $issueDate,
                    'due_date' => $dueDate,
                    'subtotal' => $subtotal,
                    'discount_amount' => $discount,
                    'amount' => $netTotal,
                    'balance' => $netTotal,
                    'is_additional_charge' => $isAdditionalCharge,
                    'adjustment_reason' => $adjustmentReason !== '' ? $adjustmentReason : null,
                    'notes' => array_key_exists('notes', $data) ? ($data['notes'] ? trim((string) $data['notes']) : null) : $locked->notes,
                    'program_name_snapshot' => "{$context['program']->code} — {$context['program']->name}",
                    'academic_year_name_snapshot' => $context['academic_year']->name,
                    'semester_name_snapshot' => $context['semester']?->name,
                    'updated_by' => $actor->id,
                ]);

                $this->persistItemsAndLocks($locked, $lineSpecs['items'], $student->id, $context['academic_year']->id, $context['semester']?->id, $isAdditionalCharge);

                $this->auditService->log(
                    'invoice_draft_updated',
                    $locked,
                    $oldValues,
                    $locked->fresh('items')->toArray(),
                    "Updated draft invoice {$locked->invoice_number}"
                );

                return $this->loadFullRelations($locked);
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'fee_structure_ids' => 'Duplicate fee charge blocked while updating draft invoice.',
            ]);
        }
    }

    /**
     * Issue a DRAFT invoice, finalizing charges on the student ledger and notifying the student.
     */
    public function issueInvoice(Invoice $invoice, User $actor): Invoice
    {
        return DB::transaction(function () use ($invoice, $actor) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $currentStatus = $locked->canonicalStatus();

            if (! $currentStatus->canTransitionTo(InvoiceStatus::ISSUED)) {
                throw ValidationException::withMessages([
                    'status' => "Cannot issue invoice from status '{$currentStatus->label()}'. Only draft invoices can be issued.",
                ]);
            }

            $account = StudentAccount::whereKey($locked->student_account_id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (! $account) {
                $account = $this->accountService->ensureAccountForStudent($locked->student_profile_id, $actor);
            }

            $acctStatus = $account->status instanceof StudentAccountStatus
                ? $account->status
                : StudentAccountStatus::tryFrom((string) $account->status);

            if ($acctStatus === StudentAccountStatus::CLOSED) {
                throw ValidationException::withMessages([
                    'student_account_id' => 'Cannot issue an invoice to a closed student financial account.',
                ]);
            }

            if ($locked->items()->count() === 0) {
                throw ValidationException::withMessages([
                    'items' => 'Cannot issue an invoice without line items.',
                ]);
            }

            $oldStatus = $locked->status;
            $locked->update([
                'student_account_id' => $account->id,
                'status' => InvoiceStatus::ISSUED->value,
                'issue_date' => $locked->issue_date?->format('Y-m-d') ?? now()->toDateString(),
                'balance' => Money::maxZero(Money::sub($locked->amount, $locked->amount_paid)),
                'issued_by' => $actor->id,
                'issued_at' => now(),
                'updated_by' => $actor->id,
            ]);

            $this->ledgerService->recalculateAccount($locked->student_profile_id);
            $this->notifyStudentIssued($locked);

            $this->auditService->log(
                'invoice_issued',
                $locked,
                ['status' => $oldStatus],
                ['status' => InvoiceStatus::ISSUED->value, 'issued_by' => $actor->id],
                "Issued draft invoice {$locked->invoice_number} ({$locked->currency} {$locked->amount})"
            );

            return $this->loadFullRelations($locked);
        });
    }

    /**
     * Cancel an eligible draft/issued/overdue invoice (never allowed once payments are applied).
     */
    public function cancelInvoice(Invoice $invoice, string $reason, User $actor): Invoice
    {
        $cleanReason = trim($reason);
        if ($cleanReason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A cancellation reason is required.',
            ]);
        }

        return DB::transaction(function () use ($invoice, $cleanReason, $actor) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $currentStatus = $locked->canonicalStatus();
            $paidAmt = Money::fromDecimalString($locked->amount_paid ?? '0.00');
            $hasCompletedPayment = $locked->payments()->where('status', 'completed')->exists()
                || $locked->allocations()->whereHas('payment', fn ($q) => $q->where('status', 'completed'))->exists();

            if ($hasCompletedPayment || Money::isPositive($paidAmt)) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot cancel an invoice that already has recorded payments.',
                ]);
            }

            if (! $currentStatus->canTransitionTo(InvoiceStatus::CANCELLED)) {
                throw ValidationException::withMessages([
                    'status' => "Invoice in '{$currentStatus->label()}' status cannot be cancelled.",
                ]);
            }

            $wasIssued = $currentStatus !== InvoiceStatus::DRAFT;
            $oldValues = $locked->only(['status', 'balance', 'cancelled_at', 'cancellation_reason']);

            // Free duplicate-charge locks cleanly while preserving invoice & line item history forever
            InvoiceFeeLock::where('invoice_id', $locked->id)->delete();

            $locked->update([
                'status' => InvoiceStatus::CANCELLED->value,
                'balance' => '0.00',
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $cleanReason,
                'updated_by' => $actor->id,
            ]);

            if ($wasIssued) {
                $this->ledgerService->recalculateAccount($locked->student_profile_id);
                $locked->loadMissing('student.user');
                if ($locked->student?->user) {
                    app(NotificationDispatchService::class)->notifyUser(
                        $locked->student->user,
                        'Fee Invoice Cancelled',
                        "Invoice {$locked->invoice_number} ({$locked->description}) has been cancelled by Finance.",
                        'finance',
                        '/my-invoices',
                        'warning',
                        ['invoice_id' => $locked->id]
                    );
                }
            }

            $this->auditService->log(
                'invoice_cancelled',
                $locked,
                $oldValues,
                [
                    'status' => InvoiceStatus::CANCELLED->value,
                    'balance' => '0.00',
                    'cancellation_reason' => $cleanReason,
                ],
                "Cancelled invoice {$locked->invoice_number} — Reason: {$cleanReason}"
            );

            return $this->loadFullRelations($locked);
        });
    }

    /**
     * Controlled transition updating past-due open invoices with positive balance to OVERDUE.
     */
    public function syncOverdueInvoices(?User $actor = null): int
    {
        return DB::transaction(function () use ($actor) {
            $today = now()->toDateString();

            $candidates = Invoice::query()
                ->whereIn('status', ['issued', 'unpaid', 'partially_paid', 'partial'])
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', $today)
                ->whereRaw('amount > amount_paid')
                ->lockForUpdate()
                ->get();

            $updatedCount = 0;

            foreach ($candidates as $inv) {
                $current = $inv->canonicalStatus();
                if (! $current->canTransitionTo(InvoiceStatus::OVERDUE)) {
                    continue;
                }

                $oldStatus = $inv->status;
                $inv->update([
                    'status' => InvoiceStatus::OVERDUE->value,
                    'balance' => Money::maxZero(Money::sub($inv->amount, $inv->amount_paid)),
                    'updated_by' => $actor?->id,
                ]);

                $this->auditService->log(
                    'invoice_marked_overdue',
                    $inv,
                    ['status' => $oldStatus],
                    ['status' => InvoiceStatus::OVERDUE->value],
                    "Marked past-due invoice {$inv->invoice_number} as overdue (Due: {$inv->due_date?->format('Y-m-d')})"
                );

                $updatedCount++;
            }

            return $updatedCount;
        });
    }

    /**
     * Validate student status, financial account, active enrollment, academic year, semester, and program compatibility.
     *
     * @param  array<string, mixed>  $data
     * @return array{account: StudentAccount, enrollment: StudentEnrollment, program: Program, academic_year: AcademicYear, semester: ?Semester, currency: string}
     */
    protected function resolveAndValidateStudentPeriodContext(StudentProfile $student, array $data, bool $lockRows): array
    {
        $studentStatus = $student->status instanceof StudentStatus
            ? $student->status
            : StudentStatus::tryFrom((string) $student->status);

        if (in_array($studentStatus, [StudentStatus::WITHDRAWN, StudentStatus::SUSPENDED, StudentStatus::GRADUATED], true)) {
            throw ValidationException::withMessages([
                'student_profile_id' => "Cannot generate invoice for a student with status '{$studentStatus->value}'.",
            ]);
        }

        $accountQuery = StudentAccount::whereNull('deleted_at')->where('student_profile_id', $student->id);
        $account = $lockRows ? $accountQuery->lockForUpdate()->first() : $accountQuery->first();

        if (! $account) {
            throw ValidationException::withMessages([
                'student_account_id' => 'Student does not have a provisioned financial account.',
            ]);
        }

        $acctStatus = $account->status instanceof StudentAccountStatus
            ? $account->status
            : StudentAccountStatus::tryFrom((string) $account->status);

        if ($acctStatus === StudentAccountStatus::CLOSED) {
            throw ValidationException::withMessages([
                'student_account_id' => 'Student financial account is closed and cannot receive new invoices.',
            ]);
        }

        $academicYearId = (int) ($data['academic_year_id'] ?? 0);
        $ayQuery = AcademicYear::whereNull('deleted_at')->whereKey($academicYearId);
        $academicYear = $lockRows ? $ayQuery->lockForUpdate()->first() : $ayQuery->first();

        if (! $academicYear) {
            throw ValidationException::withMessages([
                'academic_year_id' => 'Selected academic year was not found.',
            ]);
        }

        if (! $academicYear->is_active) {
            throw ValidationException::withMessages([
                'academic_year_id' => 'Cannot generate invoices for an inactive academic year.',
            ]);
        }

        $semester = null;
        if (! empty($data['semester_id'])) {
            $semQuery = Semester::whereNull('deleted_at')->whereKey((int) $data['semester_id']);
            $semester = $lockRows ? $semQuery->lockForUpdate()->first() : $semQuery->first();

            if (! $semester) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester was not found.',
                ]);
            }

            if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                ]);
            }

            if (! $semester->is_active) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Cannot generate invoices for an inactive semester.',
                ]);
            }
        }

        $requestedProgramId = ! empty($data['program_id']) ? (int) $data['program_id'] : null;

        $enrollmentQuery = StudentEnrollment::query()
            ->whereNull('deleted_at')
            ->where('student_profile_id', $student->id)
            ->where('academic_year_id', $academicYear->id)
            ->where('status', EnrollmentStatus::ACTIVE->value);

        if ($requestedProgramId) {
            $enrollmentQuery->where('program_id', $requestedProgramId);
        }
        if ($semester) {
            $enrollmentQuery->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $semester->id));
        }

        $enrollment = $lockRows
            ? $enrollmentQuery->orderByDesc('id')->lockForUpdate()->first()
            : $enrollmentQuery->orderByDesc('id')->first();

        if (! $enrollment) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Student does not hold an active enrollment for the specified program and academic period.',
            ]);
        }

        if (! empty($data['intake_id']) && $enrollment->intake_id && (int) $enrollment->intake_id !== (int) $data['intake_id']) {
            throw ValidationException::withMessages([
                'intake_id' => 'Student enrollment intake does not match the selected intake.',
            ]);
        }

        $programQuery = Program::whereNull('deleted_at')->whereKey($enrollment->program_id);
        $program = $lockRows ? $programQuery->lockForUpdate()->firstOrFail() : $programQuery->firstOrFail();

        if ($requestedProgramId && (int) $program->id !== $requestedProgramId) {
            throw ValidationException::withMessages([
                'program_id' => 'Requested program does not match the student active enrollment.',
            ]);
        }

        return [
            'account' => $account,
            'enrollment' => $enrollment,
            'program' => $program,
            'academic_year' => $academicYear,
            'semester' => $semester,
            'currency' => $account->currency ?: $this->defaultCurrency(),
        ];
    }

    /**
     * Resolve and validate active compatible fee structures.
     *
     * @param  array<int|string>  $feeStructureIds
     * @return Collection<int, FeeStructure>
     */
    protected function resolveApplicableStructures(
        int $programId,
        int $academicYearId,
        ?int $semesterId,
        ?int $intakeId,
        array $feeStructureIds = [],
        bool $includeOptional = false,
        bool $lockRows = false
    ): Collection {
        $ids = array_values(array_unique(array_filter(array_map('intval', $feeStructureIds))));

        if (! empty($ids)) {
            $query = FeeStructure::query()->whereIn('id', $ids);
            $structures = $lockRows ? $query->lockForUpdate()->get() : $query->get();

            if ($structures->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'fee_structure_ids' => 'One or more selected fee structures do not exist or have been archived.',
                ]);
            }

            foreach ($structures as $structure) {
                if (! $structure->is_active) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee structure '{$structure->name}' is inactive and cannot be billed.",
                    ]);
                }

                if ($structure->program_id && (int) $structure->program_id !== $programId) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee structure '{$structure->name}' is restricted to a different program.",
                    ]);
                }

                if ($structure->academic_year_id && (int) $structure->academic_year_id !== $academicYearId) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee structure '{$structure->name}' belongs to a different academic year.",
                    ]);
                }

                if ($structure->semester_id) {
                    if (! $semesterId || (int) $structure->semester_id !== $semesterId) {
                        throw ValidationException::withMessages([
                            'fee_structure_ids' => "Fee structure '{$structure->name}' belongs to a different semester.",
                        ]);
                    }
                }

                if ($structure->intake_id && $intakeId && (int) $structure->intake_id !== $intakeId) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee structure '{$structure->name}' is restricted to a different intake.",
                    ]);
                }
            }

            return $structures->values();
        }

        // Auto-select compatible active fee structures for the student/program/period
        $query = FeeStructure::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('program_id')->orWhere('program_id', $programId))
            ->where(fn ($q) => $q->whereNull('academic_year_id')->orWhere('academic_year_id', $academicYearId));

        if ($semesterId) {
            $query->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $semesterId));
        } else {
            $query->whereNull('semester_id');
        }

        if ($intakeId) {
            $query->where(fn ($q) => $q->whereNull('intake_id')->orWhere('intake_id', $intakeId));
        } else {
            $query->whereNull('intake_id');
        }

        if (! $includeOptional) {
            $query->where('is_mandatory', true);
        }

        return $lockRows
            ? $query->orderByDesc('is_mandatory')->orderBy('id')->lockForUpdate()->get()
            : $query->orderByDesc('is_mandatory')->orderBy('id')->get();
    }

    /**
     * Validate non-duplicate fee structure chargeability and calculate line-item decimal totals.
     *
     * @param  Collection<int, FeeStructure>  $structures
     * @param  array<int|string, int|string>  $quantities
     * @return array{subtotal: string, items: array<int, array<string, mixed>>}
     */
    protected function prepareValidatedLineItems(
        StudentProfile $student,
        Collection $structures,
        int $academicYearId,
        ?int $semesterId,
        array $quantities,
        bool $isAdditionalCharge,
        string $expectedCurrency,
        ?int $excludeInvoiceId = null
    ): array {
        $subtotal = '0.00';
        $items = [];

        foreach ($structures as $structure) {
            $structureCurrency = strtoupper(trim((string) ($structure->currency ?: $expectedCurrency)));
            if ($structureCurrency !== strtoupper($expectedCurrency)) {
                throw ValidationException::withMessages([
                    'fee_structure_ids' => "Fee structure '{$structure->name}' currency ({$structureCurrency}) does not match account currency ({$expectedCurrency}).",
                ]);
            }

            $qty = max(1, (int) ($quantities[$structure->id] ?? 1));
            $unitAmount = Money::fromDecimalString($structure->amount);
            if (Money::isNegative($unitAmount)) {
                throw ValidationException::withMessages([
                    'fee_structure_ids' => "Fee structure '{$structure->name}' has an invalid negative amount.",
                ]);
            }

            $scopeKey = $this->resolveFeePeriodScopeKey($structure, $academicYearId, $semesterId);

            if (! $isAdditionalCharge) {
                $existingLock = InvoiceFeeLock::where('student_profile_id', $student->id)
                    ->where('fee_structure_id', $structure->id)
                    ->where('period_scope_key', $scopeKey)
                    ->lockForUpdate()
                    ->exists();

                if ($existingLock) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee '{$structure->name}' has already been charged to this student for the selected academic period.",
                    ]);
                }

                // Also guard against legacy non-locked invoices lacking fee_lock rows
                $legacyDupQuery = Invoice::where('student_profile_id', $student->id)
                    ->where('fee_structure_id', $structure->id)
                    ->where('academic_year_id', $academicYearId)
                    ->where('status', '!=', InvoiceStatus::CANCELLED->value);

                if ($excludeInvoiceId !== null) {
                    $legacyDupQuery->where('id', '!=', $excludeInvoiceId);
                }

                if ($semesterId) {
                    $legacyDupQuery->where('semester_id', $semesterId);
                }

                if ($legacyDupQuery->lockForUpdate()->exists()) {
                    throw ValidationException::withMessages([
                        'fee_structure_ids' => "Fee '{$structure->name}' already exists on an active invoice for this student and academic period.",
                    ]);
                }
            }

            $lineTotal = Money::mul($unitAmount, $qty);
            $subtotal = Money::add($subtotal, $lineTotal);
            $typeVal = $structure->type instanceof FeeType ? $structure->type->value : (string) $structure->type;

            $items[] = [
                'structure' => $structure,
                'fee_structure_id' => $structure->id,
                'fee_code_snapshot' => $structure->code,
                'description' => $structure->name,
                'category' => $typeVal,
                'quantity' => $qty,
                'unit_amount' => $unitAmount,
                'total_amount' => $lineTotal,
                'scope_key' => $scopeKey,
            ];
        }

        return [
            'subtotal' => $subtotal,
            'items' => $items,
        ];
    }

    protected function validateDiscount(
        int|float|string|null $rawDiscount,
        string $subtotal,
        string $adjustmentReason,
        User $actor
    ): string {
        $discount = Money::fromDecimalString($rawDiscount ?? '0.00');
        if (Money::isNegative($discount)) {
            throw ValidationException::withMessages([
                'discount_amount' => 'Discount amount cannot be negative.',
            ]);
        }

        if (Money::isPositive($discount)) {
            if (! $actor->hasPermission('finance.perform_adjustments') && ! $actor->isSuperAdmin()) {
                abort(403, 'You are not authorized to apply fee discounts or financial adjustments.');
            }
            if ($adjustmentReason === '') {
                throw ValidationException::withMessages([
                    'adjustment_reason' => 'An audit justification is required when applying a discount.',
                ]);
            }
            if (Money::compare($discount, $subtotal) > 0) {
                throw ValidationException::withMessages([
                    'discount_amount' => 'Discount amount cannot exceed invoice subtotal.',
                ]);
            }
        }

        return $discount;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    protected function persistItemsAndLocks(
        Invoice $invoice,
        array $items,
        int $studentProfileId,
        int $academicYearId,
        ?int $semesterId,
        bool $isAdditionalCharge
    ): void {
        foreach ($items as $row) {
            $item = InvoiceItem::create([
                'invoice_id' => $invoice->id,
                'fee_structure_id' => $row['fee_structure_id'],
                'academic_year_id' => $academicYearId,
                'semester_id' => $semesterId ?? $row['structure']->semester_id,
                'fee_code_snapshot' => $row['fee_code_snapshot'],
                'description' => $row['description'],
                'category' => $row['category'],
                'quantity' => $row['quantity'],
                'unit_amount' => $row['unit_amount'],
                'total_amount' => $row['total_amount'],
            ]);

            if (! $isAdditionalCharge) {
                InvoiceFeeLock::create([
                    'student_profile_id' => $studentProfileId,
                    'fee_structure_id' => $row['fee_structure_id'],
                    'academic_year_id' => $academicYearId,
                    'period_scope_key' => $row['scope_key'],
                    'invoice_id' => $invoice->id,
                    'invoice_item_id' => $item->id,
                ]);
            }
        }
    }

    protected function resolveFeePeriodScopeKey(FeeStructure $structure, int $academicYearId, ?int $semesterId): string
    {
        if ($structure->semester_id) {
            return "ay:{$academicYearId}:sem:{$structure->semester_id}";
        }

        $semPart = $semesterId ?? 0;

        return "ay:{$academicYearId}:sem:{$semPart}";
    }

    protected function resolveFallbackSemesterId(int $academicYearId): int
    {
        $semester = Semester::where('academic_year_id', $academicYearId)
            ->orderByDesc('is_current')
            ->orderBy('id')
            ->first();

        if (! $semester) {
            throw ValidationException::withMessages([
                'semester_id' => 'Please select an active semester under the chosen academic year.',
            ]);
        }

        return $semester->id;
    }

    protected function generateUniqueInvoiceNumber(): string
    {
        $year = date('Y');
        $prefix = "INV-{$year}-";

        $existingNumbers = Invoice::withTrashed()
            ->where('invoice_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('invoice_number');

        $seq = 0;
        foreach ($existingNumbers as $num) {
            $parts = explode('-', (string) $num);
            if (count($parts) === 3 && ctype_digit($parts[2])) {
                $seq = max($seq, (int) $parts[2]);
            }
        }

        do {
            $seq++;
            $candidate = sprintf('%s%06d', $prefix, $seq);
        } while (Invoice::withTrashed()->where('invoice_number', $candidate)->exists());

        return $candidate;
    }

    protected function notifyStudentIssued(Invoice $invoice): void
    {
        $invoice->loadMissing('student.user');
        if (! $invoice->student?->user) {
            return;
        }

        $formatted = number_format((float) $invoice->amount, 2);
        app(NotificationDispatchService::class)->notifyUser(
            $invoice->student->user,
            'New Fee Invoice Issued',
            "Invoice {$invoice->invoice_number} for {$invoice->currency} {$formatted} ({$invoice->description}) has been issued to your student account.",
            'finance',
            "/my-invoices/{$invoice->id}",
            'info',
            ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number]
        );
    }

    protected function loadFullRelations(Invoice $invoice): Invoice
    {
        return $invoice->fresh([
            'student:id,user_id,admission_number,first_name,last_name,program_id,intake_id,status,deleted_at',
            'student.user:id,name,username,email',
            'studentAccount:id,student_profile_id,account_number,status,currency',
            'program:id,code,name,level',
            'enrollment:id,student_profile_id,program_id,class_group_id,academic_year_id,semester_id,status',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'feeStructure:id,code,name,type,deleted_at',
            'items.feeStructure:id,code,name,type',
            'items.academicYear:id,code,name',
            'items.semester:id,code,name',
            'payments.processor:id,name,username',
            'allocations.payment.processor:id,name,username',
            'allocations.allocator:id,name,username',
            'creator:id,name,username',
            'issuer:id,name,username',
            'canceller:id,name,username',
            'updater:id,name,username',
        ])->loadCount(['items', 'payments']);
    }

    protected function defaultCurrency(): string
    {
        return (string) (Setting::get('currency') ?: 'KES');
    }
}
