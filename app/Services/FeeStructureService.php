<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\FeeType;
use App\Models\AcademicYear;
use App\Models\FeeStructure;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FeeStructureService
{
    public function __construct(private AuditService $auditService) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, int>, currency: string}
     */
    public function list(array $filters = []): array
    {
        $query = FeeStructure::query()
            ->with([
                'program:id,department_id,code,name,level,is_active',
                'academicYear:id,code,name,is_current,is_active',
                'semester:id,academic_year_id,code,name,is_current,is_active',
                'intake:id,academic_year_id,name,is_active',
                'creator:id,name,username',
                'updater:id,name,username',
            ])
            ->withCount('invoices');

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (! empty($filters['program_id'])) {
            if ($filters['program_id'] === 'global') {
                $query->whereNull('program_id');
            } else {
                $query->where('program_id', (int) $filters['program_id']);
            }
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }

        if (! empty($filters['intake_id'])) {
            $query->where('intake_id', (int) $filters['intake_id']);
        }

        if (! empty($filters['type']) && $filters['type'] !== 'all') {
            $query->where('type', (string) $filters['type']);
        }

        if (isset($filters['is_active']) && $filters['is_active'] !== '' && $filters['is_active'] !== 'all') {
            $activeBool = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($activeBool !== null) {
                $query->where('is_active', $activeBool);
            }
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->orderByDesc('is_active')->orderByDesc('id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $this->getStats(),
            'currency' => Setting::get('currency') ?: 'KES',
        ];
    }

    /**
     * @return array<string, int>
     */
    public function getStats(): array
    {
        $total = FeeStructure::count();
        $active = FeeStructure::where('is_active', true)->count();
        $mandatory = FeeStructure::where('is_active', true)->where('is_mandatory', true)->count();

        return [
            'total' => $total,
            'active' => $active,
            'inactive' => max(0, $total - $active),
            'mandatory' => $mandatory,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getLookups(): array
    {
        $currency = Setting::get('currency') ?: 'KES';

        return [
            'default_currency' => $currency,
            'fee_types' => array_map(fn (FeeType $type) => [
                'value' => $type->value,
                'label' => $type->label(),
            ], FeeType::cases()),
            'programs' => Program::query()
                ->orderByDesc('is_active')
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'level', 'is_active']),
            'academic_years' => AcademicYear::query()
                ->orderByDesc('is_current')
                ->orderByDesc('start_date')
                ->get(['id', 'code', 'name', 'is_current', 'is_active']),
            'semesters' => Semester::query()
                ->orderByDesc('is_current')
                ->orderByDesc('start_date')
                ->get(['id', 'academic_year_id', 'code', 'name', 'is_current', 'is_active']),
            'intakes' => Intake::query()
                ->orderByDesc('start_date')
                ->get(['id', 'academic_year_id', 'name', 'is_active']),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?User $actor = null): FeeStructure
    {
        try {
            return DB::transaction(function () use ($data, $actor) {
                $normalized = $this->validateAndNormalizePayload($data);

                $code = ! empty($normalized['code'])
                    ? strtoupper(trim((string) $normalized['code']))
                    : $this->generateUniqueCode($normalized['academic_year_id'] ?? null);

                if (FeeStructure::withTrashed()->whereRaw('UPPER(code) = ?', [strtoupper($code)])->exists()) {
                    throw ValidationException::withMessages([
                        'code' => 'A fee structure with this code already exists.',
                    ]);
                }

                $criteriaHash = $this->computeCriteriaHash($normalized);
                $duplicate = FeeStructure::query()
                    ->where('criteria_hash', $criteriaHash)
                    ->lockForUpdate()
                    ->first();

                if (! $duplicate) {
                    $duplicate = $this->findDuplicateByColumns($normalized)->lockForUpdate()->first();
                }

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => 'A fee structure with this name, category, program, and academic period criteria already exists.',
                    ]);
                }

                $fee = FeeStructure::create([
                    'code' => $code,
                    'name' => $normalized['name'],
                    'program_id' => $normalized['program_id'],
                    'academic_year_id' => $normalized['academic_year_id'],
                    'semester_id' => $normalized['semester_id'],
                    'intake_id' => $normalized['intake_id'],
                    'amount' => $normalized['amount'],
                    'currency' => $normalized['currency'],
                    'type' => $normalized['type'],
                    'is_mandatory' => $normalized['is_mandatory'],
                    'description' => $normalized['description'],
                    'is_active' => $normalized['is_active'],
                    'effective_from' => $normalized['effective_from'],
                    'effective_to' => $normalized['effective_to'],
                    'criteria_hash' => $criteriaHash,
                    'created_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ]);

                $this->auditService->log(
                    'fee_structure_created',
                    $fee,
                    null,
                    $fee->toArray(),
                    "Created fee structure {$fee->code} ({$fee->name}) for {$fee->currency} ".number_format((float) $fee->amount, 2)
                );

                return $fee->fresh([
                    'program:id,department_id,code,name,level,is_active',
                    'academicYear:id,code,name,is_current,is_active',
                    'semester:id,academic_year_id,code,name,is_current,is_active',
                    'intake:id,academic_year_id,name,is_active',
                    'creator:id,name,username',
                    'updater:id,name,username',
                ])->loadCount('invoices');
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'name' => 'A fee structure with this code or criteria already exists.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(FeeStructure $feeStructure, array $data, ?User $actor = null): FeeStructure
    {
        try {
            return DB::transaction(function () use ($feeStructure, $data, $actor) {
                $locked = FeeStructure::whereKey($feeStructure->id)->lockForUpdate()->firstOrFail();
                $oldValues = $locked->toArray();

                $hasInvoices = $locked->invoices()->exists();
                $merged = [
                    'code' => array_key_exists('code', $data) ? $data['code'] : $locked->code,
                    'name' => array_key_exists('name', $data) ? $data['name'] : $locked->name,
                    'program_id' => array_key_exists('program_id', $data) ? $data['program_id'] : $locked->program_id,
                    'academic_year_id' => array_key_exists('academic_year_id', $data) ? $data['academic_year_id'] : $locked->academic_year_id,
                    'semester_id' => array_key_exists('semester_id', $data) ? $data['semester_id'] : $locked->semester_id,
                    'intake_id' => array_key_exists('intake_id', $data) ? $data['intake_id'] : $locked->intake_id,
                    'amount' => array_key_exists('amount', $data) ? $data['amount'] : (float) $locked->amount,
                    'currency' => array_key_exists('currency', $data) ? $data['currency'] : $locked->currency,
                    'type' => array_key_exists('type', $data)
                        ? $data['type']
                        : ($locked->type instanceof FeeType ? $locked->type->value : (string) $locked->type),
                    'is_mandatory' => array_key_exists('is_mandatory', $data) ? $data['is_mandatory'] : $locked->is_mandatory,
                    'description' => array_key_exists('description', $data) ? $data['description'] : $locked->description,
                    'is_active' => array_key_exists('is_active', $data) ? $data['is_active'] : $locked->is_active,
                    'effective_from' => array_key_exists('effective_from', $data) ? $data['effective_from'] : $locked->effective_from?->format('Y-m-d'),
                    'effective_to' => array_key_exists('effective_to', $data) ? $data['effective_to'] : $locked->effective_to?->format('Y-m-d'),
                ];

                $normalized = $this->validateAndNormalizePayload($merged, $locked);

                if ($hasInvoices) {
                    $lockedType = $locked->type instanceof FeeType ? $locked->type->value : (string) $locked->type;
                    $protectedChanged =
                        (int) ($normalized['program_id'] ?? 0) !== (int) ($locked->program_id ?? 0)
                        || (int) ($normalized['academic_year_id'] ?? 0) !== (int) ($locked->academic_year_id ?? 0)
                        || (int) ($normalized['semester_id'] ?? 0) !== (int) ($locked->semester_id ?? 0)
                        || (int) ($normalized['intake_id'] ?? 0) !== (int) ($locked->intake_id ?? 0)
                        || Money::compare($normalized['amount'], $locked->amount) !== 0
                        || strtoupper((string) $normalized['currency']) !== strtoupper((string) ($locked->currency ?: 'KES'))
                        || (string) $normalized['type'] !== $lockedType
                        || (bool) $normalized['is_mandatory'] !== (bool) $locked->is_mandatory;

                    if ($protectedChanged) {
                        throw ValidationException::withMessages([
                            'amount' => 'Historical fee structures with issued invoices cannot have their amount, category, or academic scope modified. Deactivate this structure and create a new version instead.',
                        ]);
                    }
                }

                $code = ! empty($normalized['code'])
                    ? strtoupper(trim((string) $normalized['code']))
                    : ($locked->code ?: $this->generateUniqueCode($normalized['academic_year_id'] ?? null));

                $codeTaken = FeeStructure::withTrashed()
                    ->where('id', '!=', $locked->id)
                    ->whereRaw('UPPER(code) = ?', [strtoupper($code)])
                    ->exists();
                if ($codeTaken) {
                    throw ValidationException::withMessages([
                        'code' => 'Another fee structure already uses this code.',
                    ]);
                }

                $criteriaHash = $this->computeCriteriaHash($normalized);
                $duplicate = $this->findDuplicateByColumns($normalized)
                    ->where('id', '!=', $locked->id)
                    ->lockForUpdate()
                    ->first();

                if ($duplicate) {
                    throw ValidationException::withMessages([
                        'name' => 'Another fee structure already exists for this name, category, program, and academic period.',
                    ]);
                }

                $locked->update([
                    'code' => $code,
                    'name' => $normalized['name'],
                    'program_id' => $normalized['program_id'],
                    'academic_year_id' => $normalized['academic_year_id'],
                    'semester_id' => $normalized['semester_id'],
                    'intake_id' => $normalized['intake_id'],
                    'amount' => $normalized['amount'],
                    'currency' => $normalized['currency'],
                    'type' => $normalized['type'],
                    'is_mandatory' => $normalized['is_mandatory'],
                    'description' => $normalized['description'],
                    'is_active' => $normalized['is_active'],
                    'effective_from' => $normalized['effective_from'],
                    'effective_to' => $normalized['effective_to'],
                    'criteria_hash' => $criteriaHash,
                    'updated_by' => $actor?->id,
                ]);

                $this->auditService->log(
                    'fee_structure_updated',
                    $locked,
                    $oldValues,
                    $locked->fresh()->toArray(),
                    "Updated fee structure {$locked->code} ({$locked->name})"
                );

                return $locked->fresh([
                    'program:id,department_id,code,name,level,is_active',
                    'academicYear:id,code,name,is_current,is_active',
                    'semester:id,academic_year_id,code,name,is_current,is_active',
                    'intake:id,academic_year_id,name,is_active',
                    'creator:id,name,username',
                    'updater:id,name,username',
                ])->loadCount('invoices');
            });
        } catch (UniqueConstraintViolationException $e) {
            throw ValidationException::withMessages([
                'name' => 'Another fee structure already uses this code or criteria.',
            ]);
        }
    }

    public function updateStatus(FeeStructure $feeStructure, bool $isActive, ?User $actor = null, ?string $reason = null): FeeStructure
    {
        return DB::transaction(function () use ($feeStructure, $isActive, $actor, $reason) {
            $locked = FeeStructure::whereKey($feeStructure->id)->lockForUpdate()->firstOrFail();
            $oldStatus = (bool) $locked->is_active;

            $locked->update([
                'is_active' => $isActive,
                'updated_by' => $actor?->id,
            ]);

            $action = $isActive ? 'fee_structure_activated' : 'fee_structure_deactivated';
            $suffix = $reason ? " — Reason: {$reason}" : '';
            $this->auditService->log(
                $action,
                $locked,
                ['is_active' => $oldStatus],
                ['is_active' => $isActive],
                ($isActive ? 'Activated' : 'Deactivated')." fee structure {$locked->code} ({$locked->name}){$suffix}"
            );

            return $locked->fresh([
                'program:id,department_id,code,name,level,is_active',
                'academicYear:id,code,name,is_current,is_active',
                'semester:id,academic_year_id,code,name,is_current,is_active',
                'intake:id,academic_year_id,name,is_active',
                'creator:id,name,username',
                'updater:id,name,username',
            ])->loadCount('invoices');
        });
    }

    public function delete(FeeStructure $feeStructure, ?User $actor = null): void
    {
        DB::transaction(function () use ($feeStructure, $actor) {
            $locked = FeeStructure::whereKey($feeStructure->id)->lockForUpdate()->firstOrFail();

            if ($locked->invoices()->exists()) {
                throw ValidationException::withMessages([
                    'fee_structure' => 'Cannot delete fee structure with existing student invoices. Deactivate it instead to preserve historical billing records.',
                ]);
            }

            $oldValues = $locked->toArray();
            $locked->update([
                'criteria_hash' => null,
                'updated_by' => $actor?->id,
            ]);
            $locked->delete();

            $this->auditService->log(
                'fee_structure_deleted',
                $locked,
                $oldValues,
                null,
                "Deleted unbilled fee structure {$locked->code} ({$locked->name})"
            );
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function validateAndNormalizePayload(array $data, ?FeeStructure $existing = null): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'Fee structure name is required.']);
        }

        $amount = round((float) ($data['amount'] ?? -1), 2);
        if (! is_finite($amount) || $amount < 0) {
            throw ValidationException::withMessages(['amount' => 'Fee amount must be a non-negative monetary amount.']);
        }

        $type = (string) ($data['type'] ?? 'tuition');
        if (! in_array($type, FeeType::values(), true)) {
            throw ValidationException::withMessages(['type' => 'Selected fee category is invalid.']);
        }

        $defaultCurrency = Setting::get('currency') ?: 'KES';
        $currency = strtoupper(trim((string) ($data['currency'] ?? $defaultCurrency)));
        if ($currency === '') {
            $currency = $defaultCurrency;
        }

        $programId = ! empty($data['program_id']) ? (int) $data['program_id'] : null;
        $academicYearId = ! empty($data['academic_year_id']) ? (int) $data['academic_year_id'] : null;
        $semesterId = ! empty($data['semester_id']) ? (int) $data['semester_id'] : null;
        $intakeId = ! empty($data['intake_id']) ? (int) $data['intake_id'] : null;

        if ($programId !== null) {
            $program = Program::whereKey($programId)->lockForUpdate()->first();
            if (! $program) {
                throw ValidationException::withMessages(['program_id' => 'Selected academic program was not found.']);
            }
            $isSameProgram = $existing && (int) $existing->program_id === $programId;
            if (! $program->is_active && ! $isSameProgram) {
                throw ValidationException::withMessages(['program_id' => 'Cannot link a fee structure to an inactive academic program.']);
            }
        }

        $semester = null;
        if ($semesterId !== null) {
            $semester = Semester::whereKey($semesterId)->lockForUpdate()->first();
            if (! $semester) {
                throw ValidationException::withMessages(['semester_id' => 'Selected semester was not found.']);
            }
            $isSameSem = $existing && (int) $existing->semester_id === $semesterId;
            if (! $semester->is_active && ! $isSameSem) {
                throw ValidationException::withMessages(['semester_id' => 'Cannot link a fee structure to an inactive semester.']);
            }
            if ($academicYearId === null) {
                $academicYearId = (int) $semester->academic_year_id;
            } elseif ((int) $semester->academic_year_id !== $academicYearId) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                ]);
            }
        }

        if ($intakeId !== null) {
            $intake = Intake::whereKey($intakeId)->lockForUpdate()->first();
            if (! $intake) {
                throw ValidationException::withMessages(['intake_id' => 'Selected intake was not found.']);
            }
            $isSameIntake = $existing && (int) $existing->intake_id === $intakeId;
            if (! $intake->is_active && ! $isSameIntake) {
                throw ValidationException::withMessages(['intake_id' => 'Cannot link a fee structure to an inactive intake.']);
            }
            if ($academicYearId === null) {
                $academicYearId = (int) $intake->academic_year_id;
            } elseif ((int) $intake->academic_year_id !== $academicYearId) {
                throw ValidationException::withMessages([
                    'intake_id' => 'Selected intake does not belong to the chosen academic year.',
                ]);
            }
        }

        if ($academicYearId !== null) {
            $ay = AcademicYear::whereKey($academicYearId)->lockForUpdate()->first();
            if (! $ay) {
                throw ValidationException::withMessages(['academic_year_id' => 'Selected academic year was not found.']);
            }
            $isSameAy = $existing && (int) $existing->academic_year_id === $academicYearId;
            if (! $ay->is_active && ! $isSameAy) {
                throw ValidationException::withMessages(['academic_year_id' => 'Cannot link a fee structure to an inactive academic year.']);
            }
        }

        $effectiveFrom = ! empty($data['effective_from']) ? (string) $data['effective_from'] : null;
        $effectiveTo = ! empty($data['effective_to']) ? (string) $data['effective_to'] : null;
        if ($effectiveFrom !== null && $effectiveTo !== null && $effectiveTo < $effectiveFrom) {
            throw ValidationException::withMessages([
                'effective_to' => 'Effective end date must be on or after the effective start date.',
            ]);
        }

        return [
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? strtoupper(trim((string) $data['code'])) : null,
            'name' => $name,
            'program_id' => $programId,
            'academic_year_id' => $academicYearId,
            'semester_id' => $semesterId,
            'intake_id' => $intakeId,
            'amount' => $amount,
            'currency' => $currency,
            'type' => $type,
            'is_mandatory' => array_key_exists('is_mandatory', $data) ? (bool) $data['is_mandatory'] : true,
            'description' => isset($data['description']) && trim((string) $data['description']) !== '' ? trim((string) $data['description']) : null,
            'is_active' => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
            'effective_from' => $effectiveFrom,
            'effective_to' => $effectiveTo,
        ];
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    protected function computeCriteriaHash(array $normalized): string
    {
        $parts = [
            $normalized['program_id'] ?? 'global',
            $normalized['academic_year_id'] ?? 'any_ay',
            $normalized['semester_id'] ?? 'any_sem',
            $normalized['intake_id'] ?? 'any_intake',
            strtolower((string) $normalized['type']),
            mb_strtolower(trim((string) $normalized['name'])),
        ];

        return hash('sha256', implode('|', array_map('strval', $parts)));
    }

    /**
     * @param  array<string, mixed>  $normalized
     */
    protected function findDuplicateByColumns(array $normalized)
    {
        $query = FeeStructure::query()
            ->where('type', $normalized['type'])
            ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim((string) $normalized['name']))]);

        foreach (['program_id', 'academic_year_id', 'semester_id', 'intake_id'] as $col) {
            if ($normalized[$col] === null) {
                $query->whereNull($col);
            } else {
                $query->where($col, $normalized[$col]);
            }
        }

        return $query;
    }

    protected function generateUniqueCode(?int $academicYearId = null): string
    {
        $prefix = 'FEE-'.($academicYearId ? (AcademicYear::whereKey($academicYearId)->value('code') ?: date('Y')) : date('Y'));
        $prefix = preg_replace('/[^A-Z0-9-]/', '', strtoupper((string) $prefix)) ?: 'FEE';

        $seq = (int) FeeStructure::withTrashed()->max('id') + 1;
        do {
            $candidate = sprintf('%s-%04d', $prefix, $seq);
            $seq++;
        } while (FeeStructure::withTrashed()->whereRaw('UPPER(code) = ?', [$candidate])->exists());

        return $candidate;
    }
}
