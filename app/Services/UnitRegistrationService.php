<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\Program;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\Unit;
use App\Models\UnitRegistration;
use App\Models\UnitRegistrationItem;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UnitRegistrationService
{
    /**
     * List unit registrations with search, period/program/unit/status filters, strict student scoping, pagination, and stats.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, int>}
     */
    public function list(array $filters, User $user): array
    {
        $canViewAll = $user->isSuperAdmin()
            || $user->hasAnyPermission(['registrations.view_all', 'registrations.manage']);

        $query = UnitRegistration::query()
            ->with([
                'studentProfile:id,user_id,admission_number,first_name,last_name,program_id,status',
                'studentProfile.user:id,name,email',
                'studentProfile.program:id,code,name,department_id',
                'studentProfile.enrollments:id,student_profile_id,program_id,class_group_id,academic_year_id,status',
                'studentProfile.enrollments.program:id,code,name',
                'studentProfile.enrollments.classGroup:id,code,name',
                'academicYear:id,code,name,is_active',
                'semester:id,academic_year_id,code,name,is_active',
                'approvedBy:id,name,username',
                'items.unit:id,department_id,code,name,credit_hours,type,is_active',
            ]);

        if (! $canViewAll) {
            if (! $user->studentProfile) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('unit_registrations.student_profile_id', $user->studentProfile->id);
            }
        }

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->whereHas('studentProfile', function ($sq) use ($search) {
                    $sq->where('admission_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                })
                    ->orWhereHas('items.unit', function ($uq) use ($search) {
                        $uq->where('code', 'like', "%{$search}%")
                            ->orWhere('name', 'like', "%{$search}%");
                    })
                    ->orWhere('unit_registrations.remarks', 'like', "%{$search}%");
            });
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('unit_registrations.status', strtolower(trim((string) $filters['status'])));
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('unit_registrations.academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester_id'])) {
            $query->where('unit_registrations.semester_id', (int) $filters['semester_id']);
        }

        if (! empty($filters['unit_id'])) {
            $unitId = (int) $filters['unit_id'];
            $query->whereHas('items', function ($iq) use ($unitId) {
                $iq->where('unit_id', $unitId)
                    ->where('status', '!=', 'dropped');
            });
        }

        if (! empty($filters['program_id']) && $canViewAll) {
            $programId = (int) $filters['program_id'];
            $query->where(function ($pq) use ($programId) {
                $pq->whereHas('studentProfile', fn ($sq) => $sq->where('program_id', $programId))
                    ->orWhereHas('studentProfile.enrollments', function ($eq) use ($programId) {
                        $eq->where('program_id', $programId)
                            ->where('status', EnrollmentStatus::ACTIVE->value);
                    });
            });
        }

        if (! empty($filters['student_profile_id']) && $canViewAll) {
            $query->where('unit_registrations.student_profile_id', (int) $filters['student_profile_id']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->latest('unit_registrations.id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $this->getOverviewStats($canViewAll ? null : $user->studentProfile?->id),
        ];
    }

    /**
     * Database-wide unit registration status counts.
     *
     * @return array<string, int>
     */
    public function getOverviewStats(?int $studentProfileId = null): array
    {
        $base = UnitRegistration::query();
        if ($studentProfileId !== null) {
            $base->where('student_profile_id', $studentProfileId);
        }

        $counts = (clone $base)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $draft = (int) ($counts['draft'] ?? 0);
        $submitted = (int) ($counts['submitted'] ?? 0);
        $approved = (int) ($counts['approved'] ?? 0);
        $rejected = (int) ($counts['rejected'] ?? 0);

        return [
            'total' => $draft + $submitted + $approved + $rejected,
            'draft' => $draft,
            'submitted' => $submitted,
            'approved' => $approved,
            'rejected' => $rejected,
        ];
    }

    /**
     * Return active program-eligible academic units for a student in a given academic year & semester,
     * enriched with Stage 5.1 enrollment eligibility, year-level/semester sequence matching,
     * published-pass prerequisite satisfaction, already-passed protection, and current registration state.
     *
     * @return array<string, mixed>
     */
    public function getEligibleUnits(StudentProfile $student, int $academicYearId, int $semesterId): array
    {
        $academicYear = AcademicYear::findOrFail($academicYearId);
        $semester = Semester::findOrFail($semesterId);

        if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
            throw ValidationException::withMessages([
                'semester_id' => 'Selected semester does not belong to the chosen academic year.',
            ]);
        }

        $context = $this->resolveEligibilityContext($student, $academicYear, $semester, throwOnIneligible: false);
        /** @var Program|null $program */
        $program = $context['program'];
        $studentYearLevel = (int) $context['student_year_level'];
        $semesterNumber = (int) $context['semester_number'];

        $curriculum = $this->loadProgramCurriculum($program);
        /** @var Collection<int, Unit> $eligibleUnitRows */
        $eligibleUnitRows = $curriculum['units'];
        $pivotMeta = $curriculum['pivot_meta'];

        $passedUnitIds = $this->getPublishedPassedUnitIds($student);

        $existingRegistration = UnitRegistration::with(['items.unit:id,code,name,credit_hours'])
            ->where('student_profile_id', $student->id)
            ->where('academic_year_id', $academicYear->id)
            ->where('semester_id', $semester->id)
            ->first();

        $currentlyEnrolledIds = $existingRegistration
            ? $existingRegistration->items
                ->where('status', '!=', 'dropped')
                ->pluck('unit_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $units = $eligibleUnitRows->map(function (Unit $unit) use (
            $pivotMeta,
            $passedUnitIds,
            $currentlyEnrolledIds,
            $context,
            $studentYearLevel,
            $semesterNumber
        ) {
            $meta = $pivotMeta[$unit->id] ?? [
                'is_core' => (($unit->type ?? 'Core') !== 'Elective'),
                'academic_year_level' => null,
                'semester_number' => null,
            ];

            $evaluation = $this->evaluateSingleUnit(
                $unit,
                $meta,
                $passedUnitIds,
                $studentYearLevel,
                $semesterNumber,
                (bool) $context['eligible'],
                $context['reason']
            );

            return [
                'id' => $unit->id,
                'code' => $unit->code,
                'name' => $unit->name,
                'credit_hours' => (int) ($unit->credit_hours ?? 0),
                'type' => $unit->type ?? 'Core',
                'is_core' => $meta['is_core'],
                'academic_year_level' => $meta['academic_year_level'],
                'semester_number' => $meta['semester_number'],
                'department' => $unit->department ? [
                    'id' => $unit->department->id,
                    'code' => $unit->department->code,
                    'name' => $unit->department->name,
                ] : null,
                'already_registered' => in_array((int) $unit->id, $currentlyEnrolledIds, true),
                'already_passed' => $evaluation['already_passed'],
                'year_level_met' => $evaluation['year_level_met'],
                'semester_met' => $evaluation['semester_met'],
                'prerequisite_met' => $evaluation['prerequisite_met'],
                'prerequisites' => $unit->prerequisites
                    ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])
                    ->values()
                    ->all(),
                'missing_prerequisites' => $evaluation['missing_prerequisites'],
                'can_register' => $evaluation['can_register'],
                'ineligibility_reason' => $evaluation['reason'],
            ];
        })->values()->all();

        $activeEnrollment = $context['enrollment'];

        return [
            'student' => [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim(($student->first_name ?? '').' '.($student->last_name ?? '')),
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            ],
            'enrollment_eligible' => (bool) $context['eligible'],
            'enrollment_reason' => $context['reason'],
            'student_year_level' => $studentYearLevel,
            'semester_number' => $semesterNumber,
            'active_enrollment' => $activeEnrollment ? [
                'id' => $activeEnrollment->id,
                'status' => $activeEnrollment->status instanceof EnrollmentStatus
                    ? $activeEnrollment->status->value
                    : (string) $activeEnrollment->status,
                'status_label' => ($activeEnrollment->status instanceof EnrollmentStatus
                    ? $activeEnrollment->status
                    : (EnrollmentStatus::tryFrom((string) $activeEnrollment->status) ?? EnrollmentStatus::ACTIVE))->label(),
                'class_group' => $activeEnrollment->classGroup ? [
                    'id' => $activeEnrollment->classGroup->id,
                    'code' => $activeEnrollment->classGroup->code,
                    'name' => $activeEnrollment->classGroup->name,
                ] : null,
            ] : null,
            'program' => $program ? [
                'id' => $program->id,
                'code' => $program->code,
                'name' => $program->name,
                'is_active' => (bool) $program->is_active,
            ] : null,
            'academic_year' => [
                'id' => $academicYear->id,
                'code' => $academicYear->code,
                'name' => $academicYear->name,
                'is_active' => (bool) $academicYear->is_active,
            ],
            'semester' => [
                'id' => $semester->id,
                'code' => $semester->code,
                'name' => $semester->name,
                'is_active' => (bool) $semester->is_active,
                'semester_number' => $semesterNumber,
            ],
            'existing_registration' => $existingRegistration ? [
                'id' => $existingRegistration->id,
                'status' => $existingRegistration->status,
                'remarks' => $existingRegistration->remarks,
                'unit_ids' => $currentlyEnrolledIds,
            ] : null,
            'units' => $units,
        ];
    }

    /**
     * Create or update a student's unit registration for a semester inside a concurrency-safe transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function createRegistration(StudentProfile $student, array $data, ?User $actor = null): UnitRegistration
    {
        try {
            $registration = DB::transaction(function () use ($student, $data, $actor) {
                $lockedStudent = StudentProfile::with('program')
                    ->where('id', $student->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $academicYear = AcademicYear::findOrFail((int) $data['academic_year_id']);
                $semester = Semester::findOrFail((int) $data['semester_id']);

                if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                    throw ValidationException::withMessages([
                        'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                    ]);
                }

                $context = $this->resolveEligibilityContext($lockedStudent, $academicYear, $semester, throwOnIneligible: true);

                $unitIds = array_map('intval', (array) ($data['unit_ids'] ?? []));
                $this->validateUnitSelection($lockedStudent, $unitIds, $context);

                $registration = UnitRegistration::where('student_profile_id', $lockedStudent->id)
                    ->where('academic_year_id', $academicYear->id)
                    ->where('semester_id', $semester->id)
                    ->lockForUpdate()
                    ->first();

                if (! $registration) {
                    $registration = UnitRegistration::create([
                        'student_profile_id' => $lockedStudent->id,
                        'academic_year_id' => $academicYear->id,
                        'semester_id' => $semester->id,
                        'status' => 'draft',
                        'remarks' => $data['remarks'] ?? null,
                    ]);
                } else {
                    if (in_array($registration->status, ['submitted', 'approved'], true)) {
                        throw ValidationException::withMessages([
                            'status' => 'A registration for this academic period is already submitted or approved. Use the registration update workflow.',
                        ]);
                    }

                    // Reopen a rejected registration to draft when edited (clearing stale rejection remarks unless supplied)
                    $updates = [];
                    if ($registration->status === 'rejected') {
                        $updates['status'] = 'draft';
                        $updates['remarks'] = array_key_exists('remarks', $data) ? $data['remarks'] : null;
                    } elseif (array_key_exists('remarks', $data)) {
                        $updates['remarks'] = $data['remarks'];
                    }
                    if (! empty($updates)) {
                        $registration->update($updates);
                    }
                }

                // Sync registration items cleanly
                $registration->items()->whereNotIn('unit_id', $unitIds)->delete();
                foreach ($unitIds as $unitId) {
                    UnitRegistrationItem::updateOrCreate(
                        [
                            'unit_registration_id' => $registration->id,
                            'unit_id' => $unitId,
                        ],
                        ['status' => 'enrolled']
                    );
                }

                // Optional direct approval ONLY for authorized staff with registrations.manage
                $autoApprove = filter_var($data['auto_approve'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($autoApprove && $actor && ($actor->isSuperAdmin() || $actor->hasPermission('registrations.manage'))) {
                    $registration->update([
                        'status' => 'approved',
                        'submitted_at' => now(),
                        'approved_at' => now(),
                        'approved_by' => $actor->id,
                    ]);

                    $lockedStudent->loadMissing('user');
                    app(NotificationDispatchService::class)->notifyUser(
                        $lockedStudent->user,
                        'Unit Registration Approved',
                        "Your unit registration for {$semester->name} ({$academicYear->name}) has been recorded and approved.",
                        'academic',
                        '/my-units',
                        'success',
                        ['unit_registration_id' => $registration->id]
                    );
                }

                return $registration;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'academic_year_id' => 'A unit registration already exists for this student in the selected academic period.',
            ]);
        }

        return $this->loadFullRelations($registration->fresh());
    }

    /**
     * Update units/remarks on an existing registration inside a transaction with full eligibility validation.
     * For approved registrations edited by staff, dropped units are preserved with status='dropped'.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateRegistration(UnitRegistration $registration, array $data, User $actor): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $data, $actor) {
            $student = StudentProfile::with('program')->where('id', $registration->student_profile_id)->lockForUpdate()->firstOrFail();
            $locked = UnitRegistration::where('id', $registration->id)->lockForUpdate()->firstOrFail();
            $isManager = $actor->isSuperAdmin() || $actor->hasPermission('registrations.manage');

            if (! $isManager && ! in_array($locked->status, ['draft', 'rejected'], true)) {
                throw ValidationException::withMessages([
                    'status' => 'Students can only edit draft or rejected unit registrations.',
                ]);
            }

            if (isset($data['unit_ids'])) {
                $academicYear = AcademicYear::findOrFail((int) $locked->academic_year_id);
                $semester = Semester::findOrFail((int) $locked->semester_id);
                $context = $this->resolveEligibilityContext($student, $academicYear, $semester, throwOnIneligible: true);

                $unitIds = array_map('intval', (array) $data['unit_ids']);
                $existingEnrolledUnitIds = $locked->items()
                    ->where('status', '!=', 'dropped')
                    ->pluck('unit_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $this->validateUnitSelection($student, $unitIds, $context, $locked->status === 'approved' ? $existingEnrolledUnitIds : []);

                if ($locked->status === 'approved') {
                    // Preserve academic history: mark removed units as dropped rather than hard-deleting
                    $locked->items()
                        ->whereNotIn('unit_id', $unitIds)
                        ->where('status', 'enrolled')
                        ->update(['status' => 'dropped']);

                    foreach ($unitIds as $unitId) {
                        UnitRegistrationItem::updateOrCreate(
                            [
                                'unit_registration_id' => $locked->id,
                                'unit_id' => $unitId,
                            ],
                            ['status' => 'enrolled']
                        );
                    }
                } else {
                    $locked->items()->whereNotIn('unit_id', $unitIds)->delete();
                    foreach ($unitIds as $unitId) {
                        UnitRegistrationItem::updateOrCreate(
                            [
                                'unit_registration_id' => $locked->id,
                                'unit_id' => $unitId,
                            ],
                            ['status' => 'enrolled']
                        );
                    }
                }
            }

            $updates = [];
            if (array_key_exists('remarks', $data)) {
                $updates['remarks'] = $data['remarks'];
            } elseif (! $isManager && $locked->status === 'rejected') {
                $updates['remarks'] = null;
            }
            if (! $isManager && $locked->status === 'rejected') {
                $updates['status'] = 'draft';
            }
            if (! empty($updates)) {
                $locked->update($updates);
            }

            return $this->loadFullRelations($locked->fresh());
        });
    }

    /**
     * Authorized staff lifecycle status update for a registration.
     */
    public function updateStatus(UnitRegistration $registration, string $newStatus, ?string $remarks, User $actor): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $newStatus, $remarks, $actor) {
            $student = null;
            $status = strtolower(trim($newStatus));
            if (in_array($status, ['submitted', 'approved'], true)) {
                $student = StudentProfile::with('program')->where('id', $registration->student_profile_id)->lockForUpdate()->firstOrFail();
            }
            $locked = UnitRegistration::where('id', $registration->id)->lockForUpdate()->firstOrFail();

            if (! in_array($status, ['draft', 'submitted', 'approved', 'rejected'], true)) {
                throw ValidationException::withMessages(['status' => 'Invalid registration status.']);
            }

            if ($locked->status === 'approved' && $status === 'draft') {
                throw ValidationException::withMessages([
                    'status' => 'Cannot revert an approved unit registration directly to draft.',
                ]);
            }

            if ($status === 'rejected' && empty(trim((string) $remarks))) {
                throw ValidationException::withMessages(['remarks' => 'Rejection remarks are required.']);
            }

            if (in_array($status, ['submitted', 'approved'], true)) {
                $enrolledUnitIds = $locked->items()
                    ->where('status', '!=', 'dropped')
                    ->pluck('unit_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if (empty($enrolledUnitIds)) {
                    throw ValidationException::withMessages(['unit_ids' => 'Cannot submit or approve an empty registration.']);
                }

                $student ??= StudentProfile::with('program')->where('id', $locked->student_profile_id)->lockForUpdate()->firstOrFail();
                $academicYear = AcademicYear::findOrFail((int) $locked->academic_year_id);
                $semester = Semester::findOrFail((int) $locked->semester_id);
                $context = $this->resolveEligibilityContext($student, $academicYear, $semester, throwOnIneligible: true);
                $this->validateUnitSelection($student, $enrolledUnitIds, $context);
            }

            $updates = [
                'status' => $status,
            ];
            if ($remarks !== null) {
                $updates['remarks'] = $remarks;
            }
            if ($status === 'submitted' && ! $locked->submitted_at) {
                $updates['submitted_at'] = now();
            }
            if ($status === 'approved') {
                $updates['submitted_at'] = $locked->submitted_at ?? now();
                $updates['approved_at'] = now();
                $updates['approved_by'] = $actor->id;
            } else {
                $updates['approved_at'] = null;
                $updates['approved_by'] = null;
            }

            $locked->update($updates);

            if (in_array($status, ['approved', 'rejected'], true)) {
                $locked->loadMissing('studentProfile.user');
                app(NotificationDispatchService::class)->notifyUser(
                    $locked->studentProfile?->user,
                    $status === 'approved' ? 'Unit Registration Approved' : 'Unit Registration Rejected',
                    $status === 'approved'
                        ? 'Your semester unit registration has been approved by the Registrar.'
                        : "Your unit registration requires attention: {$remarks}",
                    'academic',
                    '/my-units',
                    $status === 'approved' ? 'success' : 'warning',
                    ['unit_registration_id' => $locked->id]
                );
            }

            return $this->loadFullRelations($locked->fresh());
        });
    }

    public function submitRegistration(UnitRegistration $registration): UnitRegistration
    {
        return DB::transaction(function () use ($registration) {
            $student = StudentProfile::with('program')->where('id', $registration->student_profile_id)->lockForUpdate()->firstOrFail();
            $locked = UnitRegistration::where('id', $registration->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'draft') {
                throw ValidationException::withMessages(['status' => 'Only draft registrations can be submitted.']);
            }

            $enrolledUnitIds = $locked->items()
                ->where('status', '!=', 'dropped')
                ->pluck('unit_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (empty($enrolledUnitIds)) {
                throw ValidationException::withMessages(['unit_ids' => 'Cannot submit an empty registration.']);
            }

            // Re-validate active student, active enrollment, active academic period, and unit eligibility at submission time
            $academicYear = AcademicYear::findOrFail((int) $locked->academic_year_id);
            $semester = Semester::findOrFail((int) $locked->semester_id);
            $context = $this->resolveEligibilityContext($student, $academicYear, $semester, throwOnIneligible: true);
            $this->validateUnitSelection($student, $enrolledUnitIds, $context);

            $locked->update([
                'status' => 'submitted',
                'submitted_at' => now(),
            ]);

            $locked->loadMissing('studentProfile');
            $studentName = trim(($locked->studentProfile?->first_name ?? '').' '.($locked->studentProfile?->last_name ?? ''));
            $admNo = $locked->studentProfile?->admission_number ?? 'Student';
            app(NotificationDispatchService::class)->notifyRoles(
                ['registrar'],
                'Unit Registration Pending Review',
                "{$studentName} ({$admNo}) submitted a unit registration for approval.",
                'registration',
                '/registrations',
                'info',
                ['unit_registration_id' => $locked->id]
            );

            return $this->loadFullRelations($locked->fresh());
        });
    }

    public function approveRegistration(UnitRegistration $registration, int $userId): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $userId) {
            $student = StudentProfile::with('program')->where('id', $registration->student_profile_id)->lockForUpdate()->firstOrFail();
            $locked = UnitRegistration::where('id', $registration->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only submitted registrations can be approved.']);
            }

            $enrolledUnitIds = $locked->items()
                ->where('status', '!=', 'dropped')
                ->pluck('unit_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (empty($enrolledUnitIds)) {
                throw ValidationException::withMessages(['unit_ids' => 'Cannot approve an empty registration.']);
            }

            $academicYear = AcademicYear::findOrFail((int) $locked->academic_year_id);
            $semester = Semester::findOrFail((int) $locked->semester_id);
            $context = $this->resolveEligibilityContext($student, $academicYear, $semester, throwOnIneligible: true);
            $this->validateUnitSelection($student, $enrolledUnitIds, $context);

            $locked->update([
                'status' => 'approved',
                'approved_at' => now(),
                'approved_by' => $userId,
                'remarks' => null,
            ]);

            $locked->loadMissing('studentProfile.user');
            app(NotificationDispatchService::class)->notifyUser(
                $locked->studentProfile?->user,
                'Unit Registration Approved',
                'Your semester unit registration has been approved by the Registrar.',
                'academic',
                '/my-units',
                'success',
                ['unit_registration_id' => $locked->id]
            );

            return $this->loadFullRelations($locked->fresh());
        });
    }

    public function rejectRegistration(UnitRegistration $registration, string $remarks): UnitRegistration
    {
        return DB::transaction(function () use ($registration, $remarks) {
            $locked = UnitRegistration::where('id', $registration->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'submitted') {
                throw ValidationException::withMessages(['status' => 'Only submitted registrations can be rejected.']);
            }

            $locked->update([
                'status' => 'rejected',
                'remarks' => $remarks,
            ]);

            $locked->loadMissing('studentProfile.user');
            app(NotificationDispatchService::class)->notifyUser(
                $locked->studentProfile?->user,
                'Unit Registration Rejected',
                "Your unit registration requires attention: {$remarks}",
                'academic',
                '/my-units',
                'warning',
                ['unit_registration_id' => $locked->id]
            );

            return $this->loadFullRelations($locked->fresh());
        });
    }

    /**
     * Validate student profile status, active Stage 5.1 enrollment, active period, and program curriculum eligibility context.
     *
     * @return array{
     *     eligible: bool,
     *     reason: string|null,
     *     error_field: string|null,
     *     enrollment: StudentEnrollment|null,
     *     program: Program|null,
     *     student_year_level: int,
     *     semester_number: int
     * }
     */
    protected function resolveEligibilityContext(
        StudentProfile $student,
        AcademicYear $academicYear,
        Semester $semester,
        bool $throwOnIneligible = true
    ): array {
        $student->loadMissing(['program.department', 'intake.academicYear']);

        $enrollments = StudentEnrollment::query()
            ->with([
                'program.department',
                'classGroup:id,code,name,program_id,academic_year_id',
                'academicYear:id,code,name,start_date',
            ])
            ->where('student_profile_id', $student->id)
            ->latest('id')
            ->get();

        $hasEnrollments = $enrollments->isNotEmpty();
        $activeEnrollment = null;
        $program = null;

        if ($hasEnrollments) {
            $ayEnrollments = $enrollments->where('academic_year_id', (int) $academicYear->id);
            $activeEnrollment = $ayEnrollments->first(function (StudentEnrollment $e) {
                $status = $e->status instanceof EnrollmentStatus
                    ? $e->status
                    : EnrollmentStatus::tryFrom((string) $e->status);

                return $status === EnrollmentStatus::ACTIVE;
            });

            if ($activeEnrollment) {
                $program = $activeEnrollment->program ?? $student->program;
            } else {
                $latestForYear = $ayEnrollments->first();
                $program = $latestForYear?->program ?? $enrollments->first()?->program ?? $student->program;
            }
        } else {
            $program = $student->program;
        }

        $semesterNumber = $this->resolveSemesterNumber($academicYear, $semester);
        $studentYearLevel = $this->resolveStudentYearLevel($student, $program, $academicYear, $enrollments);

        $errorField = null;
        $reason = null;

        $studentStatus = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) $student->status;

        if (! $academicYear->is_active) {
            $errorField = 'academic_year_id';
            $reason = "Academic year {$academicYear->name} is inactive and closed for unit registration.";
        } elseif (! $semester->is_active) {
            $errorField = 'semester_id';
            $reason = "Semester {$semester->name} is inactive and closed for unit registration.";
        } elseif ($studentStatus !== StudentStatus::ACTIVE->value) {
            $errorField = 'student_profile_id';
            $reason = "Student profile status is {$studentStatus} and does not permit unit registration.";
        } elseif ($hasEnrollments && ! $activeEnrollment) {
            $errorField = 'student_profile_id';
            $latestForYear = $enrollments->where('academic_year_id', (int) $academicYear->id)->first();
            if ($latestForYear) {
                $statusEnum = $latestForYear->status instanceof EnrollmentStatus
                    ? $latestForYear->status
                    : (EnrollmentStatus::tryFrom((string) $latestForYear->status) ?? EnrollmentStatus::PENDING);

                $reason = match ($statusEnum) {
                    EnrollmentStatus::PENDING => "Student enrollment for {$academicYear->name} is pending confirmation and does not permit unit registration.",
                    EnrollmentStatus::DEFERRED => "Student enrollment for {$academicYear->name} is deferred and does not permit unit registration.",
                    EnrollmentStatus::SUSPENDED => "Student enrollment for {$academicYear->name} is suspended and restricts unit registration.",
                    EnrollmentStatus::COMPLETED => "Student enrollment for {$academicYear->name} is completed and no longer accepts unit registrations.",
                    EnrollmentStatus::WITHDRAWN => "Student enrollment for {$academicYear->name} has been withdrawn.",
                    default => "Student does not have an active enrollment for {$academicYear->name}.",
                };
            } else {
                $reason = "Student does not have an active program enrollment for academic year {$academicYear->name}.";
            }
        } elseif (! $program) {
            $errorField = 'student_profile_id';
            $reason = 'Student does not have an active program enrollment or assigned academic program.';
        } elseif (! $program->is_active) {
            $errorField = 'student_profile_id';
            $reason = "Student's enrolled program ({$program->code}) is inactive.";
        }

        if ($reason !== null && $throwOnIneligible) {
            throw ValidationException::withMessages([
                $errorField => $reason,
            ]);
        }

        return [
            'eligible' => $reason === null,
            'reason' => $reason,
            'error_field' => $errorField,
            'enrollment' => $activeEnrollment,
            'program' => $program,
            'student_year_level' => $studentYearLevel,
            'semester_number' => $semesterNumber,
        ];
    }

    /**
     * Resolve 1-based semester sequence number within the selected academic year.
     */
    protected function resolveSemesterNumber(AcademicYear $academicYear, Semester $semester): int
    {
        $combined = trim(($semester->code ?? '').' '.($semester->name ?? ''));
        if (preg_match('/\b(?:semester|sem|term)\s*([123])\b/i', $combined, $matches)) {
            return (int) $matches[1];
        }
        if (preg_match('/(?:^|[^A-Z0-9])S([123])(?:$|[^0-9])/i', (string) ($semester->code ?? ''), $matches)) {
            return (int) $matches[1];
        }

        $orderedIds = Semester::where('academic_year_id', $academicYear->id)
            ->orderBy('start_date')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $position = array_search((int) $semester->id, $orderedIds, true);

        return $position !== false ? ($position + 1) : 1;
    }

    /**
     * Resolve the student's academic year standing (Year 1, Year 2, ...) as of the target academic year.
     *
     * @param  Collection<int, StudentEnrollment>  $enrollments
     */
    protected function resolveStudentYearLevel(
        StudentProfile $student,
        ?Program $program,
        AcademicYear $targetAcademicYear,
        Collection $enrollments
    ): int {
        $yearIds = [(int) $targetAcademicYear->id];
        $targetStart = $targetAcademicYear->start_date?->toDateString();

        $isOnOrBeforeTarget = function (?AcademicYear $ay) use ($targetAcademicYear, $targetStart): bool {
            if (! $ay) {
                return false;
            }
            if ((int) $ay->id === (int) $targetAcademicYear->id) {
                return true;
            }
            $ayStart = $ay->start_date?->toDateString();
            if ($ayStart && $targetStart) {
                if ($ayStart < $targetStart) {
                    return true;
                }
                if ($ayStart > $targetStart) {
                    return false;
                }
            }

            return (int) $ay->id <= (int) $targetAcademicYear->id;
        };

        foreach ($enrollments as $enrollment) {
            if ($program && (int) $enrollment->program_id !== (int) $program->id) {
                continue;
            }

            $status = $enrollment->status instanceof EnrollmentStatus
                ? $enrollment->status->value
                : (string) $enrollment->status;

            if (! in_array($status, [
                EnrollmentStatus::ACTIVE->value,
                EnrollmentStatus::COMPLETED->value,
            ], true)) {
                continue;
            }

            if ($isOnOrBeforeTarget($enrollment->academicYear)) {
                $yearIds[] = (int) $enrollment->academic_year_id;
            }
        }

        $otherProgramAyIds = $program
            ? $enrollments
                ->filter(fn (StudentEnrollment $e) => (int) $e->program_id !== (int) $program->id)
                ->pluck('academic_year_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];

        $priorApprovedYearIds = UnitRegistration::with('academicYear:id,start_date')
            ->where('student_profile_id', $student->id)
            ->where('status', 'approved')
            ->where('academic_year_id', '!=', $targetAcademicYear->id)
            ->when(! empty($otherProgramAyIds), fn ($q) => $q->whereNotIn('academic_year_id', $otherProgramAyIds))
            ->get()
            ->filter(fn (UnitRegistration $reg) => $isOnOrBeforeTarget($reg->academicYear))
            ->pluck('academic_year_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $distinctYearIds = array_values(array_unique(array_merge($yearIds, $priorApprovedYearIds)));

        return max(1, count($distinctYearIds));
    }

    /**
     * Load active units and curriculum pivot metadata for the program (with department fallback only when program curriculum is empty).
     *
     * @return array{
     *     units: Collection<int, Unit>,
     *     has_curriculum: bool,
     *     pivot_meta: array<int, array{is_core: bool, academic_year_level: int|null, semester_number: int|null}>
     * }
     */
    protected function loadProgramCurriculum(?Program $program): array
    {
        if (! $program) {
            return [
                'units' => collect(),
                'has_curriculum' => false,
                'pivot_meta' => [],
            ];
        }

        $hasCurriculum = DB::table('program_unit')
            ->where('program_id', $program->id)
            ->exists();

        if ($hasCurriculum) {
            $programUnits = $program->units()
                ->where('units.is_active', true)
                ->with(['department:id,code,name', 'prerequisites:id,code,name'])
                ->orderBy('units.code')
                ->get();

            $pivotMeta = [];
            foreach ($programUnits as $u) {
                $pivotMeta[$u->id] = [
                    'is_core' => (bool) ($u->pivot?->is_core ?? true),
                    'academic_year_level' => $u->pivot?->academic_year_level !== null ? (int) $u->pivot->academic_year_level : null,
                    'semester_number' => $u->pivot?->semester_number !== null ? (int) $u->pivot->semester_number : null,
                ];
            }

            return [
                'units' => $programUnits,
                'has_curriculum' => true,
                'pivot_meta' => $pivotMeta,
            ];
        }

        $departmentUnits = Unit::query()
            ->where('is_active', true)
            ->where('department_id', $program->department_id)
            ->with(['department:id,code,name', 'prerequisites:id,code,name'])
            ->orderBy('code')
            ->get();

        return [
            'units' => $departmentUnits,
            'has_curriculum' => false,
            'pivot_meta' => [],
        ];
    }

    /**
     * Evaluate a single unit against already-passed protection, level/semester rules, and published-pass prerequisites.
     *
     * @param  array{is_core: bool, academic_year_level: int|null, semester_number: int|null}  $meta
     * @param  int[]  $passedUnitIds
     * @return array{
     *     already_passed: bool,
     *     year_level_met: bool,
     *     semester_met: bool,
     *     prerequisite_met: bool,
     *     missing_prerequisites: array<int, array{id: int, code: string, name: string}>,
     *     can_register: bool,
     *     reason: string|null
     * }
     */
    protected function evaluateSingleUnit(
        Unit $unit,
        array $meta,
        array $passedUnitIds,
        int $studentYearLevel,
        int $semesterNumber,
        bool $enrollmentEligible,
        ?string $enrollmentReason
    ): array {
        $alreadyPassed = in_array((int) $unit->id, $passedUnitIds, true);
        $requiredYearLevel = $meta['academic_year_level'];
        $requiredSemesterNumber = $meta['semester_number'];

        $yearLevelMet = $requiredYearLevel === null || $studentYearLevel >= $requiredYearLevel;
        $semesterMet = $requiredSemesterNumber === null || $semesterNumber === $requiredSemesterNumber;

        $missingPrereqs = $unit->prerequisites
            ->filter(fn ($p) => ! in_array((int) $p->id, $passedUnitIds, true))
            ->map(fn ($p) => ['id' => $p->id, 'code' => $p->code, 'name' => $p->name])
            ->values()
            ->all();

        $prereqMet = empty($missingPrereqs);

        $reason = null;
        if (! $unit->is_active) {
            $reason = "Unit {$unit->code} is inactive and cannot be registered.";
        } elseif ($alreadyPassed) {
            $reason = "Student has already passed unit {$unit->code}.";
        } elseif (! $yearLevelMet) {
            $reason = "Unit {$unit->code} requires Year {$requiredYearLevel} standing (current standing: Year {$studentYearLevel}).";
        } elseif (! $semesterMet) {
            $reason = "Unit {$unit->code} is scheduled for Semester {$requiredSemesterNumber}, not Semester {$semesterNumber}.";
        } elseif (! $prereqMet) {
            $missingCodes = collect($missingPrereqs)->pluck('code')->implode(', ');
            $reason = "Prerequisites not met for unit {$unit->code} (requires published pass in: {$missingCodes}).";
        } elseif (! $enrollmentEligible && $enrollmentReason) {
            $reason = $enrollmentReason;
        }

        return [
            'already_passed' => $alreadyPassed,
            'year_level_met' => $yearLevelMet,
            'semester_met' => $semesterMet,
            'prerequisite_met' => $prereqMet,
            'missing_prerequisites' => $missingPrereqs,
            'can_register' => $enrollmentEligible && $unit->is_active && ! $alreadyPassed && $yearLevelMet && $semesterMet && $prereqMet,
            'reason' => $reason,
        ];
    }

    /**
     * Validate unit selection for duplicates, active status, program curriculum eligibility,
     * year-level/semester requirements, already-passed protection, and strict published-pass prerequisite enforcement.
     *
     * @param  int[]  $unitIds
     * @param  array<string, mixed>  $context
     * @param  int[]  $existingApprovedUnitIds
     */
    protected function validateUnitSelection(
        StudentProfile $student,
        array $unitIds,
        array $context,
        array $existingApprovedUnitIds = []
    ): void {
        if (empty($unitIds)) {
            throw ValidationException::withMessages([
                'unit_ids' => 'Select at least one academic unit to register.',
            ]);
        }

        if (count($unitIds) !== count(array_unique($unitIds))) {
            throw ValidationException::withMessages([
                'unit_ids' => 'Duplicate academic units cannot be registered in the same semester.',
            ]);
        }

        /** @var Program|null $program */
        $program = $context['program'];
        $studentYearLevel = (int) $context['student_year_level'];
        $semesterNumber = (int) $context['semester_number'];

        $curriculum = $this->loadProgramCurriculum($program);
        $hasProgramCurriculum = $curriculum['has_curriculum'];
        $pivotMeta = $curriculum['pivot_meta'];
        $programUnitIds = array_map('intval', array_keys($pivotMeta));

        $passedUnitIds = $this->getPublishedPassedUnitIds($student);

        $units = Unit::with('prerequisites:id,code,name')
            ->whereIn('id', $unitIds)
            ->get()
            ->keyBy('id');

        foreach ($unitIds as $unitId) {
            /** @var Unit|null $unit */
            $unit = $units->get($unitId);
            if (! $unit) {
                throw ValidationException::withMessages([
                    'unit_ids' => "Academic unit #{$unitId} was not found.",
                ]);
            }

            if (! $unit->is_active) {
                throw ValidationException::withMessages([
                    'unit_ids' => "Unit {$unit->code} is inactive and cannot be registered.",
                ]);
            }

            if ($program) {
                if ($hasProgramCurriculum) {
                    if (! in_array((int) $unit->id, $programUnitIds, true)) {
                        throw ValidationException::withMessages([
                            'unit_ids' => "Unit {$unit->code} does not belong to the student's enrolled program ({$program->code}).",
                        ]);
                    }
                } elseif ((int) $unit->department_id !== (int) $program->department_id) {
                    throw ValidationException::withMessages([
                        'unit_ids' => "Unit {$unit->code} does not belong to the student's academic department.",
                    ]);
                }
            }

            $meta = $pivotMeta[$unit->id] ?? [
                'is_core' => (($unit->type ?? 'Core') !== 'Elective'),
                'academic_year_level' => null,
                'semester_number' => null,
            ];

            // When preserving existing units on an approved registration, enforce full rules cleanly
            $evaluation = $this->evaluateSingleUnit(
                $unit,
                $meta,
                $passedUnitIds,
                $studentYearLevel,
                $semesterNumber,
                true,
                null
            );

            $isExistingApproved = in_array((int) $unit->id, $existingApprovedUnitIds, true);
            if (! $isExistingApproved && ! $evaluation['can_register']) {
                throw ValidationException::withMessages([
                    'unit_ids' => $evaluation['reason'] ?? "Unit {$unit->code} is not eligible for registration.",
                ]);
            }
        }
    }

    /**
     * Only strictly published, passing StudentUnitResult records satisfy passed-unit & prerequisite rules.
     *
     * @return int[]
     */
    protected function getPublishedPassedUnitIds(StudentProfile $student): array
    {
        return StudentUnitResult::query()
            ->where('student_profile_id', $student->id)
            ->where('is_published', true)
            ->whereNotIn(DB::raw("LOWER(COALESCE(result_status, ''))"), ['fail', 'failed', 'incomplete', 'absent', 'draft'])
            ->whereNotIn(DB::raw("UPPER(COALESCE(grade, ''))"), ['F', 'E', 'INC', 'ABS', 'FAIL'])
            ->where(function ($q) {
                $q->whereIn(DB::raw("LOWER(COALESCE(result_status, ''))"), ['pass', 'passed'])
                    ->orWhere('grade_point', '>', 0);
            })
            ->pluck('unit_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Prerequisites are satisfied strictly by published, passed StudentUnitResult records.
     *
     * @return int[]
     */
    protected function getSatisfiedPrerequisiteUnitIds(StudentProfile $student): array
    {
        return $this->getPublishedPassedUnitIds($student);
    }

    public function loadFullRelations(UnitRegistration $registration): UnitRegistration
    {
        return $registration->load([
            'studentProfile:id,user_id,admission_number,first_name,last_name,program_id,status',
            'studentProfile.user:id,name,email',
            'studentProfile.program:id,code,name,department_id',
            'studentProfile.enrollments:id,student_profile_id,program_id,class_group_id,academic_year_id,status',
            'studentProfile.enrollments.program:id,code,name',
            'studentProfile.enrollments.classGroup:id,code,name',
            'academicYear:id,code,name,is_active',
            'semester:id,academic_year_id,code,name,is_active',
            'approvedBy:id,name,username',
            'items.unit:id,department_id,code,name,credit_hours,type,is_active',
        ]);
    }
}
