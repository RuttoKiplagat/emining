<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\Semester;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeacherAssignmentService
{
    /**
     * List teacher assignments with search, filters, strict teacher self-scoping, pagination, and stats.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator, stats: array<string, int>}
     */
    public function list(array $filters, User $user): array
    {
        $canViewAll = $user->isSuperAdmin()
            || $user->hasAnyPermission(['teacher_assignments.view', 'teacher_assignments.manage']);

        $isBrief = filter_var($filters['brief'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $query = TeacherAssignment::query();

        if ($isBrief) {
            $query->with([
                'unit:id,department_id,code,name,credit_hours,type,is_active',
                'classGroup:id,code,name,program_id,academic_year_id,semester_id,capacity,is_active',
                'academicYear:id,code,name',
                'semester:id,academic_year_id,code,name',
            ]);
        } else {
            $query->with([
                'teacherProfile:id,user_id,employee_number,first_name,last_name,phone,status',
                'teacherProfile.user:id,name,email,is_active',
                'teacherProfile.departments:id,code,name',
                'unit:id,department_id,code,name,credit_hours,type,is_active',
                'unit.department:id,code,name',
                'classGroup' => fn ($q) => $q
                    ->select('id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'capacity', 'is_active')
                    ->with(['program:id,department_id,code,name', 'program.department:id,code,name'])
                    ->withCount('activeStudents'),
                'academicYear:id,code,name',
                'semester:id,academic_year_id,code,name',
                'assignedBy:id,name,username',
                'updatedBy:id,name,username',
            ])
                ->withCount([
                    'attendanceSessions',
                    'assessments',
                    'timetableEntries',
                ]);
        }

        if (! $canViewAll) {
            if (! $user->teacherProfile) {
                $query->whereRaw('1 = 0');
            } else {
                $query->where('teacher_assignments.teacher_profile_id', $user->teacherProfile->id);
            }
        }

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (! empty($filters['teacher_profile_id']) && $canViewAll) {
            $query->where('teacher_assignments.teacher_profile_id', (int) $filters['teacher_profile_id']);
        }

        if (! empty($filters['staff_id']) && $canViewAll) {
            $staffId = trim((string) $filters['staff_id']);
            $query->whereHas('teacherProfile', function ($tq) use ($staffId) {
                $tq->where('employee_number', 'like', "%{$staffId}%");
            });
        }

        if (! empty($filters['unit_id'])) {
            $query->where('teacher_assignments.unit_id', (int) $filters['unit_id']);
        }

        if (! empty($filters['class_group_id'])) {
            $query->where('teacher_assignments.class_group_id', (int) $filters['class_group_id']);
        }

        if (! empty($filters['program_id'])) {
            $programId = (int) $filters['program_id'];
            $query->whereHas('classGroup', fn ($cq) => $cq->where('program_id', $programId));
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('teacher_assignments.academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['semester_id'])) {
            $query->where('teacher_assignments.semester_id', (int) $filters['semester_id']);
        }

        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $query->whereHas('unit', fn ($uq) => $uq->where('department_id', $deptId));
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->status((string) $filters['status']);
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 15)));
        $items = $query->latest('teacher_assignments.id')->paginate($perPage);

        return [
            'items' => $items,
            'stats' => $isBrief ? null : $this->getOverviewStats($canViewAll ? null : $user->teacherProfile?->id),
        ];
    }

    /**
     * Database-wide teacher assignment counts.
     *
     * @return array<string, int>
     */
    public function getOverviewStats(?int $teacherProfileId = null): array
    {
        $base = TeacherAssignment::query();
        if ($teacherProfileId !== null) {
            $base->where('teacher_profile_id', $teacherProfileId);
        }

        $counts = (clone $base)
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $active = (int) ($counts[TeacherAssignmentStatus::ACTIVE->value] ?? 0);
        $inactive = (int) ($counts[TeacherAssignmentStatus::INACTIVE->value] ?? 0);
        $completed = (int) ($counts[TeacherAssignmentStatus::COMPLETED->value] ?? 0);
        $cancelled = (int) ($counts[TeacherAssignmentStatus::CANCELLED->value] ?? 0);

        return [
            'total' => $active + $inactive + $completed + $cancelled,
            'active' => $active,
            'inactive' => $inactive,
            'completed' => $completed,
            'cancelled' => $cancelled,
            'distinct_teachers' => (int) (clone $base)->where('status', TeacherAssignmentStatus::ACTIVE->value)->distinct('teacher_profile_id')->count('teacher_profile_id'),
            'distinct_classes' => (int) (clone $base)->where('status', TeacherAssignmentStatus::ACTIVE->value)->distinct('class_group_id')->count('class_group_id'),
        ];
    }

    /**
     * Return eligible active teachers for assignment forms.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    public function getEligibleTeachers(array $filters = []): array
    {
        $query = TeacherProfile::query()
            ->with([
                'user:id,name,email,is_active',
                'departments:id,code,name',
            ])
            ->withCount(['assignments as active_assignments_count' => fn ($q) => $q->where('status', TeacherAssignmentStatus::ACTIVE->value)])
            ->where('status', TeacherStatus::ACTIVE->value)
            ->whereHas('user', fn ($uq) => $uq->where('is_active', true));

        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function ($q) use ($search) {
                $q->where('employee_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('email', 'like', "%{$search}%"));
            });
        }

        if (! empty($filters['department_id'])) {
            $deptId = (int) $filters['department_id'];
            $query->whereHas('departments', fn ($dq) => $dq->where('departments.id', $deptId));
        }

        return $query->orderBy('employee_number')
            ->limit(150)
            ->get()
            ->map(fn (TeacherProfile $t) => [
                'id' => $t->id,
                'employee_number' => $t->employee_number,
                'first_name' => $t->first_name,
                'last_name' => $t->last_name,
                'full_name' => trim(($t->first_name ?? '').' '.($t->last_name ?? '')),
                'email' => $t->user?->email,
                'status' => $t->status instanceof \BackedEnum ? $t->status->value : (string) $t->status,
                'active_assignments_count' => (int) ($t->active_assignments_count ?? 0),
                'departments' => $t->departments->map(fn ($d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'name' => $d->name,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }

    /**
     * Load comprehensive assignment details including workload metrics, slot history, and audit log trail.
     *
     * @return array<string, mixed>
     */
    public function loadDetails(TeacherAssignment $assignment): array
    {
        $this->loadSummaryRelations($assignment);

        $slotHistory = TeacherAssignment::withTrashed()
            ->with([
                'teacherProfile:id,employee_number,first_name,last_name',
                'academicYear:id,code,name',
                'semester:id,code,name',
                'assignedBy:id,name',
                'updatedBy:id,name',
            ])
            ->withCount(['attendanceSessions', 'assessments', 'timetableEntries'])
            ->where('unit_id', $assignment->unit_id)
            ->where('class_group_id', $assignment->class_group_id)
            ->latest('id')
            ->get()
            ->map(fn (TeacherAssignment $a) => [
                'id' => $a->id,
                'teacher_name' => $a->teacherProfile
                    ? trim(($a->teacherProfile->first_name ?? '').' '.($a->teacherProfile->last_name ?? ''))
                    : 'Unknown Teacher',
                'employee_number' => $a->teacherProfile?->employee_number,
                'academic_year' => $a->academicYear?->name,
                'semester' => $a->semester?->name,
                'status' => $a->trashed() ? 'removed' : $a->status,
                'status_label' => $a->trashed()
                    ? 'Removed'
                    : ($a->statusEnum()->label()),
                'notes' => $a->notes,
                'assigned_by' => $a->assignedBy?->name,
                'updated_by' => $a->updatedBy?->name,
                'attendance_sessions_count' => (int) ($a->attendance_sessions_count ?? 0),
                'assessments_count' => (int) ($a->assessments_count ?? 0),
                'timetable_entries_count' => (int) ($a->timetable_entries_count ?? 0),
                'created_at' => $a->created_at?->toIso8601String(),
                'updated_at' => $a->updated_at?->toIso8601String(),
                'deactivated_at' => $a->deactivated_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $auditLogs = AuditLog::with('user:id,name,username')
            ->where('auditable_type', TeacherAssignment::class)
            ->where('auditable_id', $assignment->id)
            ->latest('id')
            ->limit(30)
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
            'assignment' => $assignment,
            'slot_history' => $slotHistory,
            'audit_logs' => $auditLogs,
            'dependency_counts' => [
                'attendance_sessions' => (int) ($assignment->attendance_sessions_count ?? 0),
                'assessments' => (int) ($assignment->assessments_count ?? 0),
                'timetable_entries' => (int) ($assignment->timetable_entries_count ?? 0),
            ],
        ];
    }

    /**
     * Retrieve assignment slot history and audit trail.
     *
     * @return array<string, mixed>
     */
    public function getHistory(TeacherAssignment $assignment): array
    {
        return $this->loadDetails($assignment);
    }

    /**
     * Create a new teacher assignment inside a transaction with full validation & conflict prevention.
     *
     * @param  array<string, mixed>  $data
     */
    public function assignTeacher(array $data, ?User $actor = null): TeacherAssignment
    {
        $statusInput = strtolower(trim((string) ($data['status'] ?? TeacherAssignmentStatus::ACTIVE->value)));
        $statusEnum = TeacherAssignmentStatus::tryFrom($statusInput);

        if (! $statusEnum) {
            throw ValidationException::withMessages([
                'status' => 'Invalid assignment status.',
            ]);
        }

        if ($statusEnum->isTerminal()) {
            throw ValidationException::withMessages([
                'status' => "New assignments cannot be created directly in '{$statusEnum->label()}' status.",
            ]);
        }

        try {
            $assignment = DB::transaction(function () use ($data, $actor, $statusEnum) {
                $teacher = TeacherProfile::with('user')
                    ->where('id', (int) $data['teacher_profile_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                $class = ClassGroup::with('program')
                    ->where('id', (int) $data['class_group_id'])
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $unit = Unit::where('id', (int) $data['unit_id'])
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->firstOrFail();

                $academicYear = AcademicYear::findOrFail((int) $data['academic_year_id']);
                $semester = Semester::findOrFail((int) $data['semester_id']);

                $this->validateAssignmentIntegrity(
                    $teacher,
                    $unit,
                    $class,
                    $academicYear,
                    $semester,
                    $statusEnum->value,
                    null
                );

                $assignment = TeacherAssignment::create([
                    'teacher_profile_id' => $teacher->id,
                    'unit_id' => $unit->id,
                    'class_group_id' => $class->id,
                    'academic_year_id' => $academicYear->id,
                    'semester_id' => $semester->id,
                    'status' => $statusEnum->value,
                    'notes' => $data['notes'] ?? null,
                    'assigned_by' => $actor?->id,
                    'updated_by' => $actor?->id,
                ]);

                if ($statusEnum === TeacherAssignmentStatus::ACTIVE && $teacher->user) {
                    app(NotificationDispatchService::class)->notifyUser(
                        $teacher->user,
                        'New Teaching Assignment',
                        "You have been assigned to teach {$unit->code} ({$unit->name}) for class {$class->name} ({$semester->name}).",
                        'teaching',
                        '/teacher/responsibilities',
                        'info',
                        ['teacher_assignment_id' => $assignment->id, 'unit_id' => $unit->id, 'class_group_id' => $class->id]
                    );
                }

                return $assignment;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'unit_id' => 'An active teacher assignment already exists for this unit, class, academic year, and semester.',
            ]);
        }

        return $this->loadSummaryRelations($assignment->fresh());
    }

    /**
     * Update an existing teacher assignment while enforcing lifecycle state rules & preserving history.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateAssignment(TeacherAssignment $assignment, array $data, User $actor): TeacherAssignment
    {
        try {
            $updated = DB::transaction(function () use ($assignment, $data, $actor) {
                $locked = TeacherAssignment::where('id', $assignment->id)->lockForUpdate()->firstOrFail();
                $currentEnum = $locked->statusEnum();

                $newTeacherId = (int) ($data['teacher_profile_id'] ?? $locked->teacher_profile_id);
                $newUnitId = (int) ($data['unit_id'] ?? $locked->unit_id);
                $newClassId = (int) ($data['class_group_id'] ?? $locked->class_group_id);
                $newAyId = (int) ($data['academic_year_id'] ?? $locked->academic_year_id);
                $newSemId = (int) ($data['semester_id'] ?? $locked->semester_id);
                $statusInput = strtolower(trim((string) ($data['status'] ?? $locked->status)));

                $targetEnum = TeacherAssignmentStatus::tryFrom($statusInput);
                if (! $targetEnum) {
                    throw ValidationException::withMessages(['status' => 'Invalid assignment status.']);
                }

                $structuralChange = $newUnitId !== (int) $locked->unit_id
                    || $newClassId !== (int) $locked->class_group_id
                    || $newAyId !== (int) $locked->academic_year_id
                    || $newSemId !== (int) $locked->semester_id;

                $reassignmentOrScopeChange = $structuralChange
                    || $newTeacherId !== (int) $locked->teacher_profile_id;

                if ($currentEnum->isTerminal() && ($targetEnum !== $currentEnum || $reassignmentOrScopeChange)) {
                    throw ValidationException::withMessages([
                        'status' => "Assignments in '{$currentEnum->label()}' status are terminal and cannot be altered or reactivated.",
                    ]);
                }

                if ($targetEnum !== $currentEnum && ! $currentEnum->canTransitionTo($targetEnum)) {
                    throw ValidationException::withMessages([
                        'status' => "Transition from '{$currentEnum->label()}' to '{$targetEnum->label()}' is not permitted.",
                    ]);
                }

                if ($structuralChange && ($locked->attendanceSessions()->exists() || $locked->assessments()->exists() || $locked->timetableEntries()->exists())) {
                    throw ValidationException::withMessages([
                        'unit_id' => 'Cannot change unit, class, or academic period after attendance sessions, assessments, or timetable entries have been recorded. Deactivate this assignment and create a new assignment instead.',
                    ]);
                }

                $teacher = TeacherProfile::with('user')->where('id', $newTeacherId)->lockForUpdate()->firstOrFail();
                $class = ClassGroup::with('program')->where('id', $newClassId)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                $unit = Unit::where('id', $newUnitId)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
                $academicYear = AcademicYear::findOrFail($newAyId);
                $semester = Semester::findOrFail($newSemId);

                $this->validateAssignmentIntegrity(
                    $teacher,
                    $unit,
                    $class,
                    $academicYear,
                    $semester,
                    $targetEnum->value,
                    $locked->id
                );

                $previousTeacherId = (int) $locked->teacher_profile_id;
                $previousStatus = $currentEnum->value;

                $locked->update([
                    'teacher_profile_id' => $teacher->id,
                    'unit_id' => $unit->id,
                    'class_group_id' => $class->id,
                    'academic_year_id' => $academicYear->id,
                    'semester_id' => $semester->id,
                    'status' => $targetEnum->value,
                    'notes' => array_key_exists('notes', $data) ? $data['notes'] : $locked->notes,
                    'updated_by' => $actor->id,
                ]);

                if ($targetEnum === TeacherAssignmentStatus::ACTIVE && ($previousTeacherId !== $teacher->id || $previousStatus !== TeacherAssignmentStatus::ACTIVE->value) && $teacher->user) {
                    app(NotificationDispatchService::class)->notifyUser(
                        $teacher->user,
                        $previousTeacherId !== $teacher->id ? 'Teaching Assignment Reassigned to You' : 'Teaching Assignment Activated',
                        "You have been assigned to teach {$unit->code} ({$unit->name}) for class {$class->name}.",
                        'teaching',
                        '/teacher/responsibilities',
                        'info',
                        ['teacher_assignment_id' => $locked->id, 'unit_id' => $unit->id, 'class_group_id' => $class->id]
                    );
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'unit_id' => 'An active teacher assignment already exists for this unit, class, academic year, and semester.',
            ]);
        }

        return $this->loadSummaryRelations($updated->fresh());
    }

    /**
     * Transition a teacher assignment status while enforcing lifecycle guards and preserving academic history.
     */
    public function setStatus(TeacherAssignment $assignment, string $status, ?string $notes, User $actor): TeacherAssignment
    {
        $normalized = strtolower(trim($status));
        $targetEnum = TeacherAssignmentStatus::tryFrom($normalized);

        if (! $targetEnum) {
            throw ValidationException::withMessages(['status' => 'Invalid assignment status.']);
        }

        try {
            $updated = DB::transaction(function () use ($assignment, $targetEnum, $notes, $actor) {
                $locked = TeacherAssignment::with(['teacherProfile.user', 'unit', 'classGroup'])
                    ->where('id', $assignment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $currentEnum = $locked->statusEnum();

                if ($currentEnum->isTerminal()) {
                    throw ValidationException::withMessages([
                        'status' => "Assignments in '{$currentEnum->label()}' status are terminal and cannot transition to '{$targetEnum->label()}'.",
                    ]);
                }

                if ($targetEnum !== $currentEnum && ! $currentEnum->canTransitionTo($targetEnum)) {
                    throw ValidationException::withMessages([
                        'status' => "Transition from '{$currentEnum->label()}' to '{$targetEnum->label()}' is not permitted.",
                    ]);
                }

                $teacher = TeacherProfile::with('user')->where('id', $locked->teacher_profile_id)->lockForUpdate()->firstOrFail();
                $class = ClassGroup::with('program')->whereNull('deleted_at')->where('id', $locked->class_group_id)->lockForUpdate()->firstOrFail();
                $unit = Unit::whereNull('deleted_at')->findOrFail($locked->unit_id);
                $academicYear = AcademicYear::findOrFail($locked->academic_year_id);
                $semester = Semester::findOrFail($locked->semester_id);

                if ($targetEnum === TeacherAssignmentStatus::ACTIVE) {
                    $this->validateAssignmentIntegrity(
                        $teacher,
                        $unit,
                        $class,
                        $academicYear,
                        $semester,
                        TeacherAssignmentStatus::ACTIVE->value,
                        $locked->id
                    );
                }

                $updates = [
                    'status' => $targetEnum->value,
                    'updated_by' => $actor->id,
                ];
                if ($notes !== null) {
                    $updates['notes'] = $notes;
                }

                $locked->update($updates);

                if ($teacher->user) {
                    if ($currentEnum === TeacherAssignmentStatus::ACTIVE && in_array($targetEnum, [TeacherAssignmentStatus::INACTIVE, TeacherAssignmentStatus::CANCELLED], true)) {
                        $actionWord = $targetEnum === TeacherAssignmentStatus::CANCELLED ? 'cancelled' : 'deactivated';
                        app(NotificationDispatchService::class)->notifyUser(
                            $teacher->user,
                            'Teaching Assignment '.ucfirst($actionWord),
                            "Your assignment for {$unit->code} ({$unit->name}) in class {$class->name} has been {$actionWord}.",
                            'teaching',
                            '/teacher/responsibilities',
                            'warning',
                            ['teacher_assignment_id' => $locked->id, 'status' => $targetEnum->value]
                        );
                    } elseif ($currentEnum !== TeacherAssignmentStatus::ACTIVE && $targetEnum === TeacherAssignmentStatus::ACTIVE) {
                        app(NotificationDispatchService::class)->notifyUser(
                            $teacher->user,
                            'Teaching Assignment Reactivated',
                            "Your assignment to teach {$unit->code} ({$unit->name}) for class {$class->name} is now active.",
                            'teaching',
                            '/teacher/responsibilities',
                            'info',
                            ['teacher_assignment_id' => $locked->id, 'status' => $targetEnum->value]
                        );
                    }
                }

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'unit_id' => 'An active teacher assignment already exists for this unit, class, academic year, and semester.',
            ]);
        }

        return $this->loadSummaryRelations($updated->fresh());
    }

    /**
     * Safely remove an unused teacher assignment; blocks deletion when historical academic records exist.
     */
    public function removeAssignment(TeacherAssignment $assignment): void
    {
        DB::transaction(function () use ($assignment) {
            $locked = TeacherAssignment::where('id', $assignment->id)->lockForUpdate()->firstOrFail();

            if (
                $locked->attendanceSessions()->exists()
                || $locked->assessments()->exists()
                || $locked->timetableEntries()->exists()
            ) {
                throw ValidationException::withMessages([
                    'assignment' => 'Cannot delete this teaching assignment because attendance sessions, assessments, or timetable entries already exist. Deactivate, complete, or cancel it instead to preserve academic history.',
                ]);
            }

            $locked->delete();
        });
    }

    protected function validateAssignmentIntegrity(
        TeacherProfile $teacher,
        Unit $unit,
        ClassGroup $class,
        AcademicYear $academicYear,
        Semester $semester,
        string $targetStatus,
        ?int $ignoreAssignmentId
    ): void {
        if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
            throw ValidationException::withMessages([
                'semester_id' => 'Selected semester does not belong to the chosen academic year.',
            ]);
        }

        if ($targetStatus === TeacherAssignmentStatus::ACTIVE->value) {
            $teacherStatus = $teacher->status instanceof TeacherStatus
                ? $teacher->status
                : TeacherStatus::tryFrom((string) $teacher->status);

            if ($teacherStatus !== TeacherStatus::ACTIVE || ! $teacher->user || ! $teacher->user->is_active) {
                throw ValidationException::withMessages([
                    'teacher_profile_id' => 'Teacher is not active and cannot hold an active teaching assignment.',
                ]);
            }

            if (! $unit->is_active) {
                throw ValidationException::withMessages([
                    'unit_id' => 'Selected academic unit is not active.',
                ]);
            }

            if (! $class->is_active) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class/cohort is not active.',
                ]);
            }

            if (! $academicYear->is_active) {
                throw ValidationException::withMessages([
                    'academic_year_id' => 'Selected academic year is not active.',
                ]);
            }

            if (! $semester->is_active) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester is not active.',
                ]);
            }
        }

        // Validate unit belongs to the class's program curriculum (or same department if curriculum links not yet seeded)
        if ($class->program) {
            $programUnitIds = DB::table('program_unit')
                ->where('program_id', $class->program->id)
                ->pluck('unit_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (! empty($programUnitIds)) {
                if (! in_array((int) $unit->id, $programUnitIds, true)) {
                    throw ValidationException::withMessages([
                        'unit_id' => "Unit {$unit->code} is not linked to class program {$class->program->code}.",
                    ]);
                }
            } elseif ((int) $unit->department_id !== (int) $class->program->department_id) {
                throw ValidationException::withMessages([
                    'unit_id' => "Unit {$unit->code} does not belong to the academic department of class {$class->name}.",
                ]);
            }
        }

        if ($targetStatus === TeacherAssignmentStatus::ACTIVE->value) {
            $conflict = TeacherAssignment::query()
                ->where('unit_id', $unit->id)
                ->where('class_group_id', $class->id)
                ->where('academic_year_id', $academicYear->id)
                ->where('semester_id', $semester->id)
                ->where('status', TeacherAssignmentStatus::ACTIVE->value)
                ->when($ignoreAssignmentId, fn ($q) => $q->where('id', '!=', $ignoreAssignmentId))
                ->lockForUpdate()
                ->exists();

            if ($conflict) {
                throw ValidationException::withMessages([
                    'unit_id' => 'An active teacher assignment already exists for this unit, class, academic year, and semester.',
                ]);
            }

            if ($ignoreAssignmentId !== null) {
                $this->validateExistingTimetableConflicts(
                    $ignoreAssignmentId,
                    $teacher->id,
                    $class->id,
                    $academicYear->id,
                    $semester->id
                );
            }
        }
    }

    /**
     * Check existing timetable slots carried by this assignment against active assignments
     * when reassigning a teacher or reactivating an assignment.
     */
    protected function validateExistingTimetableConflicts(
        int $assignmentId,
        int $teacherId,
        int $classGroupId,
        int $academicYearId,
        int $semesterId
    ): void {
        $entries = TimetableEntry::where('teacher_assignment_id', $assignmentId)->get();
        if ($entries->isEmpty()) {
            return;
        }

        foreach ($entries as $entry) {
            $teacherConflict = TimetableEntry::query()
                ->where('teacher_assignment_id', '!=', $assignmentId)
                ->whereHas('teacherAssignment', function ($q) use ($teacherId, $academicYearId, $semesterId) {
                    $q->where('teacher_profile_id', $teacherId)
                        ->where('academic_year_id', $academicYearId)
                        ->where('semester_id', $semesterId)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                })
                ->where('day_of_week', $entry->day_of_week)
                ->where('start_time', '<', $entry->end_time)
                ->where('end_time', '>', $entry->start_time)
                ->exists();

            if ($teacherConflict) {
                throw ValidationException::withMessages([
                    'teacher_profile_id' => 'Selected teacher has a conflicting timetable slot on an active assignment during this period.',
                ]);
            }

            $classConflict = TimetableEntry::query()
                ->where('teacher_assignment_id', '!=', $assignmentId)
                ->whereHas('teacherAssignment', function ($q) use ($classGroupId, $academicYearId, $semesterId) {
                    $q->where('class_group_id', $classGroupId)
                        ->where('academic_year_id', $academicYearId)
                        ->where('semester_id', $semesterId)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                })
                ->where('day_of_week', $entry->day_of_week)
                ->where('start_time', '<', $entry->end_time)
                ->where('end_time', '>', $entry->start_time)
                ->exists();

            if ($classConflict) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class cohort has a conflicting timetable slot on another active assignment.',
                ]);
            }

            $roomConflict = TimetableEntry::query()
                ->where('teacher_assignment_id', '!=', $assignmentId)
                ->where('room_id', $entry->room_id)
                ->whereHas('teacherAssignment', function ($q) use ($academicYearId, $semesterId) {
                    $q->where('academic_year_id', $academicYearId)
                        ->where('semester_id', $semesterId)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                })
                ->where('day_of_week', $entry->day_of_week)
                ->where('start_time', '<', $entry->end_time)
                ->where('end_time', '>', $entry->start_time)
                ->exists();

            if ($roomConflict) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot reactivate this assignment because its scheduled room is now booked by another active assignment.',
                ]);
            }
        }
    }

    public function loadSummaryRelations(TeacherAssignment $assignment): TeacherAssignment
    {
        return $assignment->load([
            'teacherProfile:id,user_id,employee_number,first_name,last_name,phone,status',
            'teacherProfile.user:id,name,email,is_active',
            'teacherProfile.departments:id,code,name',
            'unit:id,department_id,code,name,credit_hours,type,is_active',
            'unit.department:id,code,name',
            'classGroup' => fn ($q) => $q
                ->select('id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'capacity', 'is_active')
                ->with(['program:id,department_id,code,name', 'program.department:id,code,name'])
                ->withCount('activeStudents'),
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'assignedBy:id,name,username',
            'updatedBy:id,name,username',
        ])->loadCount([
            'attendanceSessions',
            'assessments',
            'timetableEntries',
        ]);
    }
}
