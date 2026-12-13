<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\AssessmentScore;
use App\Models\AttendanceRecord;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\ExamMark;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentStatusHistory;
use App\Models\StudentUnitResult;
use App\Models\UnitRegistration;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class StudentEnrollmentService
{
    /**
     * List student enrollments with filters, strict student self-scoping, pagination, and overview stats.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, int>}
     */
    public function list(array $filters, User $user): array
    {
        $canViewAll = $user->isSuperAdmin()
            || $user->hasAnyPermission(['enrollments.view', 'enrollments.manage']);

        $query = StudentEnrollment::query()
            ->with([
                'studentProfile:id,user_id,admission_number,first_name,last_name,phone,status',
                'studentProfile.user:id,name,email',
                'program:id,department_id,code,name,level,is_active',
                'program.department:id,code,name',
                'classGroup' => fn ($q) => $q
                    ->select('id', 'code', 'name', 'capacity', 'is_active')
                    ->withCount('activeStudents'),
                'academicYear:id,code,name,is_current,is_active',
                'semester:id,academic_year_id,code,name,is_current,is_active',
                'intake:id,name,is_active',
                'enrolledBy:id,name,username',
                'updatedBy:id,name,username',
            ]);

        if (! $canViewAll) {
            if (! $user->studentProfile) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('student_enrollments.student_profile_id', $user->studentProfile->id);
            }
        }

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (! empty($filters['program_id'])) {
            $query->where('student_enrollments.program_id', (int) $filters['program_id']);
        }

        if (! empty($filters['class_group_id'])) {
            $query->where('student_enrollments.class_group_id', (int) $filters['class_group_id']);
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('student_enrollments.academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester_id'])) {
            $query->where('student_enrollments.semester_id', (int) $filters['semester_id']);
        }

        if (! empty($filters['student_profile_id']) && $canViewAll) {
            $query->where('student_enrollments.student_profile_id', (int) $filters['student_profile_id']);
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->status((string) $filters['status']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->latest('student_enrollments.id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $this->getOverviewStats($canViewAll ? null : $user->studentProfile?->id),
        ];
    }

    /**
     * Database-wide enrollment status counts (scoped to a student when non-staff).
     *
     * @return array<string, int>
     */
    public function getOverviewStats(?int $studentProfileId = null): array
    {
        $base = StudentEnrollment::query();
        if ($studentProfileId !== null) {
            $base->where('student_profile_id', $studentProfileId);
        }

        $counts = (clone $base)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $active = (int) ($counts['active'] ?? 0);
        $pending = (int) ($counts['pending'] ?? 0);
        $deferred = (int) ($counts['deferred'] ?? 0);
        $suspended = (int) ($counts['suspended'] ?? 0);
        $completed = (int) ($counts['completed'] ?? 0);
        $withdrawn = (int) ($counts['withdrawn'] ?? 0);

        return [
            'total' => $active + $pending + $deferred + $suspended + $completed + $withdrawn,
            'active' => $active,
            'pending' => $pending,
            'deferred' => $deferred,
            'suspended' => $suspended,
            'completed' => $completed,
            'withdrawn' => $withdrawn,
        ];
    }

    /**
     * Return students eligible for enrollment (excludes withdrawn & graduated students).
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function getEligibleStudents(array $filters = []): array
    {
        $academicYearId = ! empty($filters['academic_year_id']) ? (int) $filters['academic_year_id'] : null;
        $programId = ! empty($filters['program_id']) ? (int) $filters['program_id'] : null;
        $onlyUnenrolled = filter_var($filters['only_unenrolled'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = StudentProfile::query()
            ->with([
                'user:id,name,email,is_active',
                'program:id,code,name,department_id',
                'intake:id,name',
                'classes' => fn ($q) => $q->wherePivot('status', 'active')->select('classes.id', 'classes.code', 'classes.name', 'classes.program_id'),
                'enrollments' => fn ($q) => $q
                    ->whereIn('status', [EnrollmentStatus::ACTIVE->value, EnrollmentStatus::PENDING->value])
                    ->select('id', 'student_profile_id', 'program_id', 'academic_year_id', 'class_group_id', 'status'),
            ])
            ->whereNotIn('status', [StudentStatus::WITHDRAWN->value, StudentStatus::GRADUATED->value]);

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('admission_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('email', 'like', "%{$search}%"));
            });
        }

        if ($programId !== null) {
            $query->where('program_id', $programId);
        }

        if ($onlyUnenrolled && $academicYearId !== null) {
            $query->whereDoesntHave('enrollments', function ($eq) use ($academicYearId) {
                $eq->where('academic_year_id', $academicYearId)
                    ->whereIn('status', [EnrollmentStatus::ACTIVE->value, EnrollmentStatus::PENDING->value]);
            });
        }

        return $query->orderBy('admission_number')
            ->limit(150)
            ->get()
            ->map(function (StudentProfile $st) use ($academicYearId) {
                $activeClass = $st->classes->first();
                $hasYearEnrollment = $academicYearId !== null
                    ? $st->enrollments->contains(fn ($e) => (int) $e->academic_year_id === $academicYearId)
                    : false;

                return [
                    'id' => $st->id,
                    'admission_number' => $st->admission_number,
                    'full_name' => trim(($st->first_name ?? '').' '.($st->last_name ?? '')),
                    'email' => $st->user?->email,
                    'status' => $st->status instanceof \BackedEnum ? $st->status->value : (string) $st->status,
                    'program_id' => $st->program_id,
                    'program' => $st->program ? [
                        'id' => $st->program->id,
                        'code' => $st->program->code,
                        'name' => $st->program->name,
                    ] : null,
                    'intake' => $st->intake ? [
                        'id' => $st->intake->id,
                        'name' => $st->intake->name,
                    ] : null,
                    'active_class' => $activeClass ? [
                        'id' => $activeClass->id,
                        'code' => $activeClass->code,
                        'name' => $activeClass->name,
                    ] : null,
                    'has_active_enrollment_for_year' => $hasYearEnrollment,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Load comprehensive enrollment detail payload including history, cohort records, and unit registrations.
     *
     * @return array<string, mixed>
     */
    public function loadDetails(StudentEnrollment $enrollment): array
    {
        $enrollment->load([
            'studentProfile.user:id,name,email,is_active',
            'program:id,department_id,code,name,level,duration_months,is_active',
            'program.department:id,code,name',
            'classGroup' => fn ($q) => $q
                ->select('id', 'code', 'name', 'capacity', 'is_active', 'program_id', 'academic_year_id', 'semester_id')
                ->withCount('activeStudents'),
            'academicYear:id,code,name,start_date,end_date,is_current,is_active',
            'semester:id,academic_year_id,code,name,start_date,end_date,is_current,is_active',
            'intake:id,name,is_active',
            'enrolledBy:id,name,username',
            'updatedBy:id,name,username',
        ]);

        $studentId = $enrollment->student_profile_id;

        $enrollmentHistory = StudentEnrollment::with([
            'program:id,code,name',
            'classGroup:id,code,name',
            'academicYear:id,code,name',
            'semester:id,code,name',
            'enrolledBy:id,name',
        ])
            ->where('student_profile_id', $studentId)
            ->latest('id')
            ->get()
            ->map(fn (StudentEnrollment $e) => [
                'id' => $e->id,
                'status' => $e->status instanceof EnrollmentStatus ? $e->status->value : (string) $e->status,
                'status_label' => ($e->status instanceof EnrollmentStatus ? $e->status : EnrollmentStatus::ACTIVE)->label(),
                'enrollment_date' => $e->enrollment_date?->format('Y-m-d'),
                'remarks' => $e->remarks,
                'program' => $e->program ? ['id' => $e->program->id, 'code' => $e->program->code, 'name' => $e->program->name] : null,
                'class_group' => $e->classGroup ? ['id' => $e->classGroup->id, 'code' => $e->classGroup->code, 'name' => $e->classGroup->name] : null,
                'academic_year' => $e->academicYear ? ['id' => $e->academicYear->id, 'code' => $e->academicYear->code, 'name' => $e->academicYear->name] : null,
                'semester' => $e->semester ? ['id' => $e->semester->id, 'code' => $e->semester->code, 'name' => $e->semester->name] : null,
                'enrolled_by' => $e->enrolledBy?->name,
                'created_at' => $e->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $statusHistory = StudentStatusHistory::with('changedBy:id,name')
            ->where('student_profile_id', $studentId)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (StudentStatusHistory $h) => [
                'id' => $h->id,
                'old_status' => $h->old_status,
                'new_status' => $h->new_status,
                'reason' => $h->reason,
                'changed_by' => $h->changedBy?->name ?? 'System',
                'created_at' => $h->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $classHistory = $enrollment->studentProfile
            ? $enrollment->studentProfile->classes()
                ->with(['program:id,code,name', 'academicYear:id,code,name', 'semester:id,code,name'])
                ->orderByDesc('class_student.updated_at')
                ->get()
                ->map(fn (ClassGroup $c) => [
                    'id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name,
                    'program' => $c->program?->name,
                    'academic_year' => $c->academicYear?->name,
                    'semester' => $c->semester?->name,
                    'pivot_status' => $c->pivot?->status ?? 'active',
                    'assigned_at' => $c->pivot?->created_at?->toIso8601String(),
                    'updated_at' => $c->pivot?->updated_at?->toIso8601String(),
                ])
                ->values()
                ->all()
            : [];

        $unitRegistrations = UnitRegistration::with([
            'academicYear:id,code,name',
            'semester:id,code,name',
            'items.unit:id,code,name,credit_hours',
        ])
            ->where('student_profile_id', $studentId)
            ->latest('id')
            ->get()
            ->map(fn (UnitRegistration $reg) => [
                'id' => $reg->id,
                'status' => $reg->status,
                'academic_year' => $reg->academicYear?->name,
                'semester' => $reg->semester?->name,
                'units_count' => $reg->items->where('status', '!=', 'dropped')->count(),
                'total_credits' => (int) $reg->items->where('status', '!=', 'dropped')->sum(fn ($i) => (int) ($i->unit?->credit_hours ?? 0)),
                'submitted_at' => $reg->submitted_at?->toIso8601String(),
                'approved_at' => $reg->approved_at?->toIso8601String(),
                'items' => $reg->items->map(fn ($i) => [
                    'id' => $i->id,
                    'unit_id' => $i->unit_id,
                    'unit_code' => $i->unit?->code,
                    'unit_name' => $i->unit?->name,
                    'credit_hours' => (int) ($i->unit?->credit_hours ?? 0),
                    'status' => $i->status,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        $auditLogs = AuditLog::with('user:id,name,username')
            ->where('auditable_type', StudentEnrollment::class)
            ->where('auditable_id', $enrollment->id)
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'action' => $log->action,
                'description' => $log->description,
                'old_values' => $log->old_values,
                'new_values' => $log->new_values,
                'performed_by' => $log->user?->name ?? 'System',
                'created_at' => $log->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'enrollment' => $enrollment,
            'enrollment_history' => $enrollmentHistory,
            'status_history' => $statusHistory,
            'class_history' => $classHistory,
            'unit_registrations' => $unitRegistrations,
            'audit_logs' => $auditLogs,
        ];
    }

    /**
     * Retrieve focused enrollment history, class cohort history, student status history, and audit trail.
     *
     * @return array<string, mixed>
     */
    public function getHistory(StudentEnrollment $enrollment): array
    {
        $details = $this->loadDetails($enrollment);

        return [
            'enrollment_id' => $enrollment->id,
            'student_profile_id' => $enrollment->student_profile_id,
            'enrollment_history' => $details['enrollment_history'],
            'status_history' => $details['status_history'],
            'class_history' => $details['class_history'],
            'audit_logs' => $details['audit_logs'],
        ];
    }

    /**
     * Retrieve all enrollment records and status audit history for a specific student.
     *
     * @return array<string, mixed>
     */
    public function getStudentHistory(StudentProfile $student): array
    {
        $student->loadMissing(['user:id,name,email', 'program:id,code,name']);

        $enrollments = StudentEnrollment::with([
            'program:id,department_id,code,name,level,is_active',
            'program.department:id,code,name',
            'classGroup' => fn ($q) => $q->select('id', 'code', 'name', 'capacity', 'is_active')->withCount('activeStudents'),
            'academicYear:id,code,name,is_current,is_active',
            'semester:id,academic_year_id,code,name,is_current,is_active',
            'intake:id,name,is_active',
            'enrolledBy:id,name,username',
            'updatedBy:id,name,username',
        ])
            ->where('student_profile_id', $student->id)
            ->latest('id')
            ->get();

        $statusHistory = StudentStatusHistory::with('changedBy:id,name')
            ->where('student_profile_id', $student->id)
            ->latest('id')
            ->limit(30)
            ->get()
            ->map(fn (StudentStatusHistory $h) => [
                'id' => $h->id,
                'old_status' => $h->old_status,
                'new_status' => $h->new_status,
                'reason' => $h->reason,
                'changed_by' => $h->changedBy?->name ?? 'System',
                'created_at' => $h->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return [
            'student' => [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim(($student->first_name ?? '').' '.($student->last_name ?? '')),
                'email' => $student->user?->email,
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            ],
            'enrollments' => $enrollments,
            'status_history' => $statusHistory,
        ];
    }

    /**
     * Create a new student enrollment inside a transaction with full integrity & capacity validation.
     *
     * @param  array<string, mixed>  $data
     */
    public function enrollStudent(array $data, User $actor): StudentEnrollment
    {
        try {
            $enrollment = DB::transaction(function () use ($data, $actor) {
                $student = StudentProfile::where('id', (int) $data['student_profile_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $studentStatus = $student->status instanceof StudentStatus
                    ? $student->status
                    : StudentStatus::tryFrom((string) $student->status);

                if (in_array($studentStatus, [StudentStatus::WITHDRAWN, StudentStatus::GRADUATED], true)) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Cannot enroll a withdrawn or graduated student.',
                    ]);
                }

                $program = Program::whereNull('deleted_at')->findOrFail((int) $data['program_id']);
                if (! $program->is_active) {
                    throw ValidationException::withMessages([
                        'program_id' => 'Cannot enroll student into an inactive academic program.',
                    ]);
                }

                $academicYear = AcademicYear::findOrFail((int) $data['academic_year_id']);
                if (! $academicYear->is_active) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => 'Cannot enroll student into an inactive academic year.',
                    ]);
                }

                $semester = null;
                if (! empty($data['semester_id'])) {
                    $semester = Semester::findOrFail((int) $data['semester_id']);
                    if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                        throw ValidationException::withMessages([
                            'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                        ]);
                    }
                    if (! $semester->is_active) {
                        throw ValidationException::withMessages([
                            'semester_id' => 'Selected semester is not active.',
                        ]);
                    }
                }

                $intake = null;
                if (! empty($data['intake_id'])) {
                    $intake = Intake::findOrFail((int) $data['intake_id']);
                    if (! $intake->is_active) {
                        throw ValidationException::withMessages([
                            'intake_id' => 'Selected intake is not active.',
                        ]);
                    }
                }

                $statusEnum = EnrollmentStatus::tryFrom((string) ($data['status'] ?? 'active')) ?? EnrollmentStatus::ACTIVE;

                if ($statusEnum->isTerminal()) {
                    throw ValidationException::withMessages([
                        'status' => "Cannot create a new enrollment directly in {$statusEnum->label()} status.",
                    ]);
                }

                $class = null;
                if (! empty($data['class_group_id'])) {
                    $class = ClassGroup::where('id', (int) $data['class_group_id'])
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    $this->validateClassCompatibility($class, $program, $academicYear, $semester, $student, $statusEnum === EnrollmentStatus::ACTIVE);
                }

                if ($statusEnum->isBlockingDuplicate()) {
                    $this->assertNoDuplicateEnrollment($student->id, $program->id, $academicYear->id, null, $statusEnum);
                }

                $enrollment = StudentEnrollment::create([
                    'student_profile_id' => $student->id,
                    'program_id' => $program->id,
                    'class_group_id' => $class?->id,
                    'academic_year_id' => $academicYear->id,
                    'semester_id' => $semester?->id,
                    'intake_id' => $intake?->id ?? $student->intake_id,
                    'status' => $statusEnum->value,
                    'enrollment_date' => $data['enrollment_date'] ?? now()->toDateString(),
                    'remarks' => $data['remarks'] ?? null,
                    'enrolled_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);

                // Sync student profile & class cohort membership when active
                if ($statusEnum === EnrollmentStatus::ACTIVE) {
                    $this->syncStudentProfileOnActivation($student, $program, $intake, $actor, $data['remarks'] ?? null);

                    if ($class) {
                        $this->activateClassMembership($student, $class, $academicYear->id);
                    }
                } elseif (! $student->program_id) {
                    $student->update(['program_id' => $program->id]);
                }

                app(StudentAccountService::class)->ensureAccountForStudent($student->id, $actor);

                $student->loadMissing('user');
                app(NotificationDispatchService::class)->notifyUser(
                    $student->user,
                    'Program Enrollment Recorded',
                    "You have been enrolled in {$program->code} — {$program->name} for {$academicYear->name} ({$statusEnum->label()}).",
                    'academic',
                    '/my-program',
                    'info',
                    ['student_enrollment_id' => $enrollment->id, 'program_id' => $program->id]
                );

                return $enrollment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Student already has an active or pending enrollment for this program and academic year.',
            ]);
        }

        return $this->loadSummaryRelations($enrollment->fresh());
    }

    /**
     * Update an existing enrollment (program/class/period/status) inside a transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateEnrollment(StudentEnrollment $enrollment, array $data, User $actor): StudentEnrollment
    {
        try {
            $updated = DB::transaction(function () use ($enrollment, $data, $actor) {
                $student = StudentProfile::where('id', $enrollment->student_profile_id)->lockForUpdate()->firstOrFail();
                $locked = StudentEnrollment::where('id', $enrollment->id)->lockForUpdate()->firstOrFail();

                $previousStatus = $locked->status instanceof EnrollmentStatus ? $locked->status : EnrollmentStatus::ACTIVE;

                if ($previousStatus->isTerminal()) {
                    throw ValidationException::withMessages([
                        'status' => "Cannot modify a {$previousStatus->label()} enrollment record. Create a new enrollment if re-enrolling.",
                    ]);
                }

                $programId = (int) ($data['program_id'] ?? $locked->program_id);
                $academicYearId = (int) ($data['academic_year_id'] ?? $locked->academic_year_id);
                $semesterId = array_key_exists('semester_id', $data)
                    ? ($data['semester_id'] ? (int) $data['semester_id'] : null)
                    : $locked->semester_id;
                $intakeId = array_key_exists('intake_id', $data)
                    ? ($data['intake_id'] ? (int) $data['intake_id'] : null)
                    : $locked->intake_id;
                $classGroupId = array_key_exists('class_group_id', $data)
                    ? ($data['class_group_id'] ? (int) $data['class_group_id'] : null)
                    : $locked->class_group_id;

                $requireStatusChange = filter_var($data['_require_status_change'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $newStatusEnum = isset($data['status'])
                    ? (EnrollmentStatus::tryFrom((string) $data['status']) ?? $previousStatus)
                    : $previousStatus;

                if ($requireStatusChange && $newStatusEnum === $previousStatus) {
                    throw ValidationException::withMessages([
                        'status' => "Enrollment is already {$previousStatus->label()}.",
                    ]);
                }

                if ($newStatusEnum !== $previousStatus && ! $previousStatus->canTransitionTo($newStatusEnum)) {
                    throw ValidationException::withMessages([
                        'status' => "Invalid enrollment status transition from {$previousStatus->label()} to {$newStatusEnum->label()}.",
                    ]);
                }

                $program = Program::whereNull('deleted_at')->findOrFail($programId);
                $isActivating = $newStatusEnum === EnrollmentStatus::ACTIVE;
                if (($programId !== (int) $locked->program_id || ($isActivating && $previousStatus !== EnrollmentStatus::ACTIVE)) && ! $program->is_active) {
                    throw ValidationException::withMessages([
                        'program_id' => 'Cannot assign or activate enrollment in an inactive academic program.',
                    ]);
                }

                $academicYear = AcademicYear::findOrFail($academicYearId);
                if (($academicYearId !== (int) $locked->academic_year_id || ($isActivating && $previousStatus !== EnrollmentStatus::ACTIVE)) && ! $academicYear->is_active) {
                    throw ValidationException::withMessages([
                        'academic_year_id' => 'Cannot assign or activate enrollment in an inactive academic year.',
                    ]);
                }

                $semester = null;
                if ($semesterId !== null) {
                    $semester = Semester::findOrFail($semesterId);
                    if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                        throw ValidationException::withMessages([
                            'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                        ]);
                    }
                    if (($semesterId !== (int) $locked->semester_id || ($isActivating && $previousStatus !== EnrollmentStatus::ACTIVE)) && ! $semester->is_active) {
                        throw ValidationException::withMessages([
                            'semester_id' => 'Selected semester is not active.',
                        ]);
                    }
                }

                $intake = $intakeId !== null ? Intake::findOrFail($intakeId) : null;
                if ($intake && ($intakeId !== (int) $locked->intake_id || ($isActivating && $previousStatus !== EnrollmentStatus::ACTIVE)) && ! $intake->is_active) {
                    throw ValidationException::withMessages([
                        'intake_id' => 'Selected intake is not active.',
                    ]);
                }

                $newClass = null;
                if ($classGroupId !== null) {
                    $newClass = ClassGroup::where('id', $classGroupId)
                        ->whereNull('deleted_at')
                        ->lockForUpdate()
                        ->firstOrFail();

                    $this->validateClassCompatibility($newClass, $program, $academicYear, $semester, $student, $newStatusEnum === EnrollmentStatus::ACTIVE);
                }

                if ($newStatusEnum->isBlockingDuplicate()) {
                    $this->assertNoDuplicateEnrollment($student->id, $program->id, $academicYear->id, $locked->id, $newStatusEnum);
                }

                $previousClassId = $locked->class_group_id;

                $locked->update([
                    'program_id' => $program->id,
                    'class_group_id' => $newClass?->id,
                    'academic_year_id' => $academicYear->id,
                    'semester_id' => $semester?->id,
                    'intake_id' => $intake?->id,
                    'status' => $newStatusEnum->value,
                    'enrollment_date' => $data['enrollment_date'] ?? $locked->enrollment_date,
                    'remarks' => array_key_exists('remarks', $data) ? $data['remarks'] : $locked->remarks,
                    'updated_by' => $actor->id,
                ]);

                // Handle class transitions & status sync
                if ($newStatusEnum === EnrollmentStatus::ACTIVE) {
                    $this->syncStudentProfileOnActivation($student, $program, $intake, $actor, $data['remarks'] ?? null);

                    if ($previousClassId && $newClass === null) {
                        $this->updateClassPivotStatus($student, (int) $previousClassId, 'dropped');
                    } elseif ($previousClassId && $previousClassId !== $newClass?->id) {
                        $this->updateClassPivotStatus($student, (int) $previousClassId, 'transferred');
                    }
                    if ($newClass) {
                        $this->activateClassMembership($student, $newClass, $academicYear->id);
                    }
                } elseif (in_array($newStatusEnum, [EnrollmentStatus::DEFERRED, EnrollmentStatus::SUSPENDED, EnrollmentStatus::WITHDRAWN, EnrollmentStatus::COMPLETED], true)) {
                    if ($previousClassId) {
                        $this->updateClassPivotStatus($student, (int) $previousClassId, 'dropped');
                    }
                    if ($newClass && $newClass->id !== $previousClassId) {
                        $this->updateClassPivotStatus($student, $newClass->id, 'dropped');
                    }
                    if ($previousStatus !== $newStatusEnum) {
                        $this->syncStudentProfileOnDeactivation($student, $newStatusEnum, $actor, $data['remarks'] ?? null, $locked->id);
                    }
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Student already has an active or pending enrollment for this program and academic year.',
            ]);
        }

        return $this->loadSummaryRelations($updated->fresh());
    }

    /**
     * Transition enrollment lifecycle status safely with strict state-machine validation, history & cohort sync.
     */
    public function updateStatus(StudentEnrollment $enrollment, string $newStatus, ?string $remarks, User $actor): StudentEnrollment
    {
        $statusEnum = EnrollmentStatus::tryFrom($newStatus);
        if (! $statusEnum) {
            throw ValidationException::withMessages(['status' => 'Invalid enrollment status provided.']);
        }

        $currentStatus = $enrollment->status instanceof EnrollmentStatus
            ? $enrollment->status
            : (EnrollmentStatus::tryFrom((string) $enrollment->status) ?? EnrollmentStatus::ACTIVE);

        if ($currentStatus === $statusEnum) {
            throw ValidationException::withMessages([
                'status' => "Enrollment is already {$currentStatus->label()}.",
            ]);
        }

        if (! $currentStatus->canTransitionTo($statusEnum)) {
            throw ValidationException::withMessages([
                'status' => "Invalid enrollment status transition from {$currentStatus->label()} to {$statusEnum->label()}.",
            ]);
        }

        $updated = $this->updateEnrollment($enrollment, array_filter([
            'status' => $statusEnum->value,
            'remarks' => $remarks,
            '_require_status_change' => true,
        ], fn ($v) => $v !== null), $actor);

        $updated->loadMissing(['studentProfile.user', 'program', 'academicYear']);
        app(NotificationDispatchService::class)->notifyUser(
            $updated->studentProfile?->user,
            'Enrollment Status Updated',
            "Your enrollment in {$updated->program?->code} ({$updated->academicYear?->name}) is now {$statusEnum->label()}.",
            'academic',
            '/my-program',
            $statusEnum === EnrollmentStatus::ACTIVE ? 'success' : 'warning',
            ['student_enrollment_id' => $updated->id, 'status' => $statusEnum->value]
        );

        return $updated;
    }

    /**
     * Safely soft-delete an isolated enrollment while protecting active or historically linked enrollments.
     */
    public function deleteEnrollment(StudentEnrollment $enrollment): void
    {
        DB::transaction(function () use ($enrollment) {
            $locked = StudentEnrollment::where('id', $enrollment->id)->lockForUpdate()->firstOrFail();
            $status = $locked->status instanceof EnrollmentStatus ? $locked->status : EnrollmentStatus::ACTIVE;

            if ($status === EnrollmentStatus::ACTIVE) {
                throw ValidationException::withMessages([
                    'enrollment' => 'Cannot delete an active enrollment. Update its status to deferred or withdrawn instead to preserve academic history.',
                ]);
            }

            $hasRegistrations = UnitRegistration::where('student_profile_id', $locked->student_profile_id)
                ->where('academic_year_id', $locked->academic_year_id)
                ->exists();

            $hasAcademicRecords = AttendanceRecord::where('student_profile_id', $locked->student_profile_id)->exists()
                || AssessmentScore::where('student_profile_id', $locked->student_profile_id)->exists()
                || StudentUnitResult::where('student_profile_id', $locked->student_profile_id)->exists()
                || ExamMark::where('student_profile_id', $locked->student_profile_id)->exists();

            if ($hasRegistrations || $hasAcademicRecords) {
                throw ValidationException::withMessages([
                    'enrollment' => 'Cannot delete enrollment because unit registrations or academic records exist. Keep the enrollment record with withdrawn or completed status.',
                ]);
            }

            $locked->delete();
        });
    }

    protected function validateClassCompatibility(
        ClassGroup $class,
        Program $program,
        AcademicYear $academicYear,
        ?Semester $semester,
        StudentProfile $student,
        bool $checkCapacity
    ): void {
        if (! $class->is_active) {
            throw ValidationException::withMessages([
                'class_group_id' => 'Cannot assign student to an inactive class/cohort.',
            ]);
        }

        if ((int) $class->program_id !== (int) $program->id) {
            throw ValidationException::withMessages([
                'class_group_id' => 'Selected class/cohort does not belong to the chosen academic program.',
            ]);
        }

        if ((int) $class->academic_year_id !== (int) $academicYear->id) {
            throw ValidationException::withMessages([
                'class_group_id' => 'Selected class/cohort does not match the chosen academic year.',
            ]);
        }

        if ($semester && $class->semester_id && (int) $class->semester_id !== (int) $semester->id) {
            throw ValidationException::withMessages([
                'class_group_id' => 'Selected class/cohort does not match the chosen semester.',
            ]);
        }

        if ($checkCapacity && $class->capacity > 0) {
            $alreadyActiveInClass = $class->activeStudents()
                ->where('student_profiles.id', $student->id)
                ->exists();

            if (! $alreadyActiveInClass && $class->activeStudents()->count() >= $class->capacity) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class/cohort has reached its maximum capacity.',
                ]);
            }
        }
    }

    protected function assertNoDuplicateEnrollment(
        int $studentProfileId,
        int $programId,
        int $academicYearId,
        ?int $ignoreEnrollmentId,
        EnrollmentStatus $targetStatus
    ): void {
        $sameProgramExists = StudentEnrollment::query()
            ->where('student_profile_id', $studentProfileId)
            ->where('program_id', $programId)
            ->where('academic_year_id', $academicYearId)
            ->whereIn('status', [EnrollmentStatus::PENDING->value, EnrollmentStatus::ACTIVE->value])
            ->when($ignoreEnrollmentId, fn ($q) => $q->where('id', '!=', $ignoreEnrollmentId))
            ->exists();

        if ($sameProgramExists) {
            throw ValidationException::withMessages([
                'student_profile_id' => 'Student already has an active or pending enrollment for this program and academic year.',
            ]);
        }

        if ($targetStatus === EnrollmentStatus::ACTIVE) {
            $otherProgramActive = StudentEnrollment::query()
                ->where('student_profile_id', $studentProfileId)
                ->where('academic_year_id', $academicYearId)
                ->where('program_id', '!=', $programId)
                ->where('status', EnrollmentStatus::ACTIVE->value)
                ->when($ignoreEnrollmentId, fn ($q) => $q->where('id', '!=', $ignoreEnrollmentId))
                ->exists();

            if ($otherProgramActive) {
                throw ValidationException::withMessages([
                    'program_id' => 'Student already has an active enrollment in another program for this academic year. Complete, defer, or withdraw that enrollment first.',
                ]);
            }
        }
    }

    protected function syncStudentProfileOnActivation(
        StudentProfile $student,
        Program $program,
        ?Intake $intake,
        User $actor,
        ?string $remarks
    ): void {
        $oldStatus = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) $student->status;

        $updates = ['program_id' => $program->id];
        if ($intake) {
            $updates['intake_id'] = $intake->id;
        }
        if ($oldStatus !== StudentStatus::ACTIVE->value) {
            $updates['status'] = StudentStatus::ACTIVE->value;
        }

        $student->update($updates);

        if ($oldStatus !== StudentStatus::ACTIVE->value) {
            StudentStatusHistory::create([
                'student_profile_id' => $student->id,
                'old_status' => $oldStatus,
                'new_status' => StudentStatus::ACTIVE->value,
                'reason' => $remarks ?: "Activated via program enrollment ({$program->code})",
                'changed_by' => $actor->id,
            ]);
        }
    }

    protected function syncStudentProfileOnDeactivation(
        StudentProfile $student,
        EnrollmentStatus $newEnrollmentStatus,
        User $actor,
        ?string $remarks,
        int $currentEnrollmentId
    ): void {
        // Keep student profile active if another active enrollment exists
        $hasOtherActive = StudentEnrollment::where('student_profile_id', $student->id)
            ->where('id', '!=', $currentEnrollmentId)
            ->where('status', EnrollmentStatus::ACTIVE->value)
            ->exists();

        if ($hasOtherActive) {
            return;
        }

        $mappedStudentStatus = match ($newEnrollmentStatus) {
            EnrollmentStatus::DEFERRED => StudentStatus::DEFERRED->value,
            EnrollmentStatus::SUSPENDED => StudentStatus::SUSPENDED->value,
            EnrollmentStatus::WITHDRAWN => StudentStatus::WITHDRAWN->value,
            default => null,
        };

        if (! $mappedStudentStatus) {
            return;
        }

        $oldStatus = $student->status instanceof StudentStatus
            ? $student->status->value
            : (string) $student->status;

        if ($oldStatus !== $mappedStudentStatus) {
            $student->update(['status' => $mappedStudentStatus]);
            StudentStatusHistory::create([
                'student_profile_id' => $student->id,
                'old_status' => $oldStatus,
                'new_status' => $mappedStudentStatus,
                'reason' => $remarks ?: "Enrollment status changed to {$newEnrollmentStatus->label()}",
                'changed_by' => $actor->id,
            ]);
        }
    }

    protected function activateClassMembership(StudentProfile $student, ClassGroup $targetClass, int $academicYearId): void
    {
        // Mark any other active cohort for the same academic year as transferred
        $otherActiveClassIds = $student->classes()
            ->where('classes.academic_year_id', $academicYearId)
            ->where('classes.id', '!=', $targetClass->id)
            ->wherePivot('status', 'active')
            ->pluck('classes.id')
            ->all();

        foreach ($otherActiveClassIds as $oldClassId) {
            $student->classes()->updateExistingPivot($oldClassId, ['status' => 'transferred']);
        }

        $existingPivot = $targetClass->students()->where('student_profile_id', $student->id)->first();
        if ($existingPivot) {
            $targetClass->students()->updateExistingPivot($student->id, ['status' => 'active']);
        } else {
            $targetClass->students()->attach($student->id, ['status' => 'active']);
        }
    }

    protected function updateClassPivotStatus(StudentProfile $student, int $classGroupId, string $pivotStatus): void
    {
        $exists = DB::table('class_student')
            ->where('class_group_id', $classGroupId)
            ->where('student_profile_id', $student->id)
            ->where('status', 'active')
            ->exists();

        if ($exists) {
            $student->classes()->updateExistingPivot($classGroupId, ['status' => $pivotStatus]);
        }
    }

    protected function loadSummaryRelations(StudentEnrollment $enrollment): StudentEnrollment
    {
        return $enrollment->load([
            'studentProfile:id,user_id,admission_number,first_name,last_name,phone,status',
            'studentProfile.user:id,name,email',
            'program:id,department_id,code,name,level,is_active',
            'program.department:id,code,name',
            'classGroup' => fn ($q) => $q
                ->select('id', 'code', 'name', 'capacity', 'is_active')
                ->withCount('activeStudents'),
            'academicYear:id,code,name,is_current,is_active',
            'semester:id,academic_year_id,code,name,is_current,is_active',
            'intake:id,name,is_active',
            'enrolledBy:id,name,username',
            'updatedBy:id,name,username',
        ]);
    }
}
