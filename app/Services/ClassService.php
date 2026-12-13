<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Intake;
use App\Models\Program;
use App\Models\Semester;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClassService
{
    /**
     * List classes/cohorts with search, program/academic-year/semester/status filters, and pagination.
     *
     * @param  array<string, mixed>  $filters
     * @return array{items: LengthAwarePaginator|Collection, stats: array<string, int>}
     */
    public function list(array $filters = []): array
    {
        $query = ClassGroup::query()
            ->with([
                'program:id,department_id,code,name,level,is_active',
                'program.department:id,code,name',
                'academicYear:id,code,name,is_current,is_active',
                'semester:id,academic_year_id,code,name,is_current,is_active',
                'intake:id,academic_year_id,name,is_active',
            ])
            ->withCount([
                'activeStudents',
                'students',
                'teacherAssignments' => fn ($q) => $q->where('status', 'active'),
            ]);

        if (! empty($filters['search'])) {
            $query->search((string) $filters['search']);
        }

        if (isset($filters['program_id']) && $filters['program_id'] !== '' && $filters['program_id'] !== null) {
            $query->forProgram((int) $filters['program_id']);
        }

        if (isset($filters['academic_year_id']) && $filters['academic_year_id'] !== '' && $filters['academic_year_id'] !== null) {
            $query->forAcademicYear((int) $filters['academic_year_id']);
        }

        if (isset($filters['semester_id']) && $filters['semester_id'] !== '' && $filters['semester_id'] !== null) {
            $query->forSemester((int) $filters['semester_id']);
        }

        $status = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        if ($status === 'active' || $status === 'inactive') {
            $query->status($status);
        } elseif (array_key_exists('is_active', $filters) && $filters['is_active'] !== null && $filters['is_active'] !== '') {
            $boolVal = filter_var($filters['is_active'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($boolVal !== null) {
                $query->where('classes.is_active', $boolVal);
            }
        }

        $returnAll = filter_var($filters['all'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if ($returnAll) {
            $items = $query->orderBy('classes.name')->get();
        } else {
            $perPage = (int) ($filters['per_page'] ?? 15);
            $perPage = max(1, min(100, $perPage));
            $items = $query->latest('classes.id')->paginate($perPage);
        }

        return [
            'items' => $items,
            'stats' => $this->getOverviewStats(),
        ];
    }

    /**
     * Return true database-wide class statistics (independent of current pagination slice).
     *
     * @return array<string, int>
     */
    public function getOverviewStats(): array
    {
        $totalClasses = ClassGroup::count();
        $activeClasses = ClassGroup::active()->count();
        $totalEnrolled = DB::table('class_student')
            ->join('classes', 'classes.id', '=', 'class_student.class_group_id')
            ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
            ->whereNull('classes.deleted_at')
            ->whereNull('student_profiles.deleted_at')
            ->where('class_student.status', 'active')
            ->count();
        $totalCapacity = (int) ClassGroup::active()->sum('capacity');

        return [
            'total_classes' => $totalClasses,
            'active_classes' => $activeClasses,
            'inactive_classes' => max(0, $totalClasses - $activeClasses),
            'total_enrolled_students' => $totalEnrolled,
            'total_capacity' => $totalCapacity,
            'classes_with_students' => ClassGroup::has('activeStudents')->count(),
        ];
    }

    /**
     * Load complete class details including program, department, academic period, active enrolled
     * student roster, teacher assignments, and occupancy counts.
     */
    public function loadDetails(ClassGroup $class): ClassGroup
    {
        $class->load([
            'program:id,department_id,code,name,level,is_active',
            'program.department:id,code,name',
            'academicYear:id,code,name,start_date,end_date,is_current,is_active',
            'semester:id,academic_year_id,code,name,start_date,end_date,is_current,is_active',
            'intake:id,academic_year_id,name,start_date,end_date,is_active',
            'activeStudents' => fn ($q) => $q
                ->select('student_profiles.id', 'student_profiles.admission_number', 'student_profiles.first_name', 'student_profiles.last_name', 'student_profiles.program_id', 'student_profiles.status')
                ->orderBy('student_profiles.admission_number'),
            'historicalStudents' => fn ($q) => $q
                ->select('student_profiles.id', 'student_profiles.admission_number', 'student_profiles.first_name', 'student_profiles.last_name', 'student_profiles.program_id', 'student_profiles.status')
                ->orderByDesc('class_student.updated_at')
                ->limit(50),
            'teacherAssignments' => fn ($q) => $q
                ->where('status', 'active')
                ->with([
                    'teacherProfile:id,employee_number,first_name,last_name,status',
                    'unit:id,code,name,credit_hours',
                    'academicYear:id,code,name',
                    'semester:id,code,name',
                ])
                ->latest('id')
                ->limit(25),
        ])->loadCount([
            'activeStudents',
            'students',
            'teacherAssignments' => fn ($q) => $q->where('status', 'active'),
        ]);

        return $class;
    }

    /**
     * Create a new class/cohort inside a database transaction.
     *
     * @param  array<string, mixed>  $data
     */
    public function createClass(array $data): ClassGroup
    {
        $class = DB::transaction(function () use ($data) {
            $program = Program::whereNull('deleted_at')->findOrFail($data['program_id']);
            if (! $program->is_active) {
                throw ValidationException::withMessages([
                    'program_id' => 'Cannot create a class for an inactive program.',
                ]);
            }

            $academicYear = AcademicYear::findOrFail($data['academic_year_id']);
            if (! $academicYear->is_active) {
                throw ValidationException::withMessages([
                    'academic_year_id' => 'Cannot create a class for an inactive academic year.',
                ]);
            }

            $semester = Semester::findOrFail($data['semester_id']);
            if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                ]);
            }
            if (! $semester->is_active) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Cannot create a class for an inactive semester.',
                ]);
            }

            if (! empty($data['intake_id'])) {
                $intake = Intake::findOrFail($data['intake_id']);
                if (! $intake->is_active) {
                    throw ValidationException::withMessages([
                        'intake_id' => 'Cannot link a class to an inactive intake.',
                    ]);
                }
            }

            if (empty($data['code'])) {
                $data['code'] = $this->generateUniqueClassCode($program->code);
            }
            if (! array_key_exists('is_active', $data)) {
                $data['is_active'] = true;
            }

            return ClassGroup::create($data);
        });

        return $this->loadSummaryRelations($class);
    }

    /**
     * Update an existing class/cohort inside a database transaction with integrity protections.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateClass(ClassGroup $class, array $data): ClassGroup
    {
        DB::transaction(function () use ($class, $data) {
            $lockedClass = ClassGroup::where('id', $class->id)->lockForUpdate()->firstOrFail();
            $activeCount = $lockedClass->activeStudents()->count();
            $hasEnrollments = StudentEnrollment::where('class_group_id', $lockedClass->id)->exists();
            $hasAssignments = TeacherAssignment::where('class_group_id', $lockedClass->id)->exists();

            // Protect existing students/enrollments/assignments from incompatible program reassignment
            if (isset($data['program_id']) && (int) $data['program_id'] !== (int) $lockedClass->program_id) {
                if ($activeCount > 0 || $hasEnrollments || $hasAssignments) {
                    throw ValidationException::withMessages([
                        'program_id' => "Cannot change program while active students ({$activeCount}), enrollments, or teacher assignments exist for this class.",
                    ]);
                }

                $program = Program::whereNull('deleted_at')->findOrFail($data['program_id']);
                if (! $program->is_active) {
                    throw ValidationException::withMessages([
                        'program_id' => 'Cannot change class to an inactive program.',
                    ]);
                }
            }

            $targetAyId = (int) ($data['academic_year_id'] ?? $lockedClass->academic_year_id);
            $targetSemId = (int) ($data['semester_id'] ?? $lockedClass->semester_id);
            $periodChanged = $targetAyId !== (int) $lockedClass->academic_year_id
                || $targetSemId !== (int) $lockedClass->semester_id;

            if ($periodChanged && ($activeCount > 0 || $hasEnrollments || $hasAssignments)) {
                throw ValidationException::withMessages([
                    'academic_year_id' => 'Cannot change academic year or semester while students, enrollments, or teacher assignments are linked to this class.',
                ]);
            }

            $academicYear = AcademicYear::findOrFail($targetAyId);
            if ($targetAyId !== (int) $lockedClass->academic_year_id && ! $academicYear->is_active) {
                throw ValidationException::withMessages([
                    'academic_year_id' => 'Cannot assign class to an inactive academic year.',
                ]);
            }

            $semester = Semester::findOrFail($targetSemId);
            if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Selected semester does not belong to the chosen academic year.',
                ]);
            }
            if ($targetSemId !== (int) $lockedClass->semester_id && ! $semester->is_active) {
                throw ValidationException::withMessages([
                    'semester_id' => 'Cannot assign class to an inactive semester.',
                ]);
            }

            if (array_key_exists('intake_id', $data) && $data['intake_id'] !== null && (int) $data['intake_id'] !== (int) $lockedClass->intake_id) {
                $intake = Intake::findOrFail($data['intake_id']);
                if (! $intake->is_active) {
                    throw ValidationException::withMessages([
                        'intake_id' => 'Cannot link class to an inactive intake.',
                    ]);
                }
            }

            // Protect existing enrollment against reducing bounded capacity below active headcount
            if (array_key_exists('capacity', $data)) {
                $newCapacity = (int) $data['capacity'];
                if ($newCapacity > 0 && $newCapacity < $activeCount) {
                    throw ValidationException::withMessages([
                        'capacity' => "Capacity cannot be lower than the current active student count ({$activeCount}).",
                    ]);
                }
            }

            $lockedClass->update($data);
        });

        return $this->loadSummaryRelations($class->fresh());
    }

    /**
     * Activate or deactivate a class/cohort inside a database transaction.
     */
    public function setActiveStatus(ClassGroup $class, bool $isActive): ClassGroup
    {
        DB::transaction(function () use ($class, $isActive) {
            $locked = ClassGroup::where('id', $class->id)->lockForUpdate()->firstOrFail();

            if ($isActive) {
                $program = Program::whereNull('deleted_at')->find($locked->program_id);
                if (! $program || ! $program->is_active) {
                    throw ValidationException::withMessages([
                        'is_active' => 'Cannot activate class while its owning academic program is inactive.',
                    ]);
                }
            }

            $locked->update(['is_active' => $isActive]);
        });

        return $this->loadSummaryRelations($class->fresh());
    }

    /**
     * Inspect dependent student enrollment and teaching records before allowing soft-deletion.
     *
     * @return array{blocked: bool, reason: string|null, field_error: string|null}
     */
    public function checkDeletionDependencies(ClassGroup $class): array
    {
        if ($class->activeStudents()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete class: active students are currently enrolled in this class. Please remove students first or deactivate the class instead.',
                'field_error' => 'Cannot delete class with active enrolled students.',
            ];
        }

        if (StudentEnrollment::where('class_group_id', $class->id)->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete class: student enrollment records are linked to this class. Deactivate the class instead to preserve enrollment history.',
                'field_error' => 'Cannot delete class with linked student enrollments.',
            ];
        }

        if ($class->teacherAssignments()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete class: teachers are assigned to teach units in this class. Please remove teacher assignments first or deactivate the class instead.',
                'field_error' => 'Cannot delete class with associated teacher assignments.',
            ];
        }

        if ($class->students()->exists()) {
            return [
                'blocked' => true,
                'reason' => 'Cannot delete class: historical student cohort records exist for this class. Please deactivate the class instead to preserve enrollment history.',
                'field_error' => 'Cannot delete class with historical student enrollment records.',
            ];
        }

        return [
            'blocked' => false,
            'reason' => null,
            'field_error' => null,
        ];
    }

    /**
     * Soft-delete an isolated class/cohort inside an atomic locked transaction.
     */
    public function deleteClass(ClassGroup $class): void
    {
        DB::transaction(function () use ($class) {
            $locked = ClassGroup::where('id', $class->id)->lockForUpdate()->firstOrFail();
            $dependency = $this->checkDeletionDependencies($locked);
            if ($dependency['blocked']) {
                throw ValidationException::withMessages([
                    'class' => $dependency['field_error'],
                    'reason' => $dependency['reason'],
                ]);
            }
            $locked->delete();
        });
    }

    /**
     * Enroll a student into a class with row locking, active checks, program compatibility,
     * duplicate prevention, enrollment synchronization, and capacity enforcement.
     */
    public function addStudentToClass(ClassGroup $class, StudentProfile $student, ?User $actor = null): ClassGroup
    {
        return DB::transaction(function () use ($class, $student, $actor) {
            // Lock StudentProfile BEFORE ClassGroup to match StudentEnrollmentService lock ordering
            $lockedStudent = StudentProfile::where('id', $student->id)->lockForUpdate()->firstOrFail();
            $lockedClass = ClassGroup::where('id', $class->id)->lockForUpdate()->firstOrFail();

            if (! $lockedClass->is_active) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Cannot enroll students into an inactive class.',
                ]);
            }

            $program = Program::whereNull('deleted_at')->find($lockedClass->program_id);
            if (! $program || ! $program->is_active) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Cannot enroll students into a class whose academic program is inactive.',
                ]);
            }

            $academicYear = AcademicYear::find($lockedClass->academic_year_id);
            if (! $academicYear || ! $academicYear->is_active) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Cannot enroll students into a class whose academic year is inactive.',
                ]);
            }

            if ($lockedClass->semester_id) {
                $semester = Semester::find($lockedClass->semester_id);
                if (! $semester || ! $semester->is_active) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Cannot enroll students into a class whose semester is inactive.',
                    ]);
                }
            }

            if ($lockedStudent->status instanceof StudentStatus && $lockedStudent->status !== StudentStatus::ACTIVE) {
                throw ValidationException::withMessages([
                    'student_profile_id' => 'Only active students can be enrolled into a class.',
                ]);
            }

            // Check program compatibility
            if ((int) $lockedStudent->program_id !== (int) $lockedClass->program_id) {
                throw ValidationException::withMessages([
                    'student_id' => 'Student program does not match the class program.',
                    'student_profile_id' => 'Student program does not match the class program.',
                ]);
            }

            // Check if already active in class
            $existing = $lockedClass->students()->where('student_profile_id', $lockedStudent->id)->first();
            if ($existing && $existing->pivot->status === 'active') {
                throw ValidationException::withMessages([
                    'student_id' => 'Student is already active in this class.',
                    'student_profile_id' => 'Student is already active in this class.',
                ]);
            }

            // Sync with Stage 5.1 StudentEnrollment when enrollments exist for this academic year
            $ayEnrollments = StudentEnrollment::where('student_profile_id', $lockedStudent->id)
                ->where('academic_year_id', $lockedClass->academic_year_id)
                ->lockForUpdate()
                ->get();

            if ($ayEnrollments->isNotEmpty()) {
                $activeEnrollment = $ayEnrollments->first(function (StudentEnrollment $e) {
                    $st = $e->status instanceof EnrollmentStatus ? $e->status : EnrollmentStatus::tryFrom((string) $e->status);

                    return $st === EnrollmentStatus::ACTIVE;
                });

                if (! $activeEnrollment) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Student does not hold an active enrollment for this class academic year.',
                    ]);
                }

                if ((int) $activeEnrollment->program_id !== (int) $lockedClass->program_id) {
                    throw ValidationException::withMessages([
                        'student_profile_id' => 'Student enrollment program does not match the class program.',
                    ]);
                }

                $activeEnrollment->update(array_filter([
                    'class_group_id' => $lockedClass->id,
                    'updated_by' => $actor?->id,
                ], fn ($v) => $v !== null));
            }

            // Check capacity
            $currentMembers = $lockedClass->activeStudents()->count();
            if ($lockedClass->capacity > 0 && $currentMembers >= $lockedClass->capacity) {
                throw ValidationException::withMessages([
                    'student_id' => 'Class capacity exceeded.',
                    'student_profile_id' => 'Class capacity exceeded.',
                ]);
            }

            // Transition any other active cohort for this student in the same academic year to transferred
            $otherActiveClassIds = $lockedStudent->classes()
                ->where('classes.academic_year_id', $lockedClass->academic_year_id)
                ->where('classes.id', '!=', $lockedClass->id)
                ->wherePivot('status', 'active')
                ->pluck('classes.id')
                ->all();
            foreach ($otherActiveClassIds as $oldClassId) {
                $lockedStudent->classes()->updateExistingPivot($oldClassId, ['status' => 'transferred']);
            }

            if ($existing) {
                $lockedClass->students()->updateExistingPivot($lockedStudent->id, ['status' => 'active']);
            } else {
                $lockedClass->students()->attach($lockedStudent->id, ['status' => 'active']);
            }

            return $this->loadDetails($lockedClass->fresh());
        });
    }

    /**
     * Mark a student as dropped/transferred from a class while syncing linked enrollment cohorts.
     */
    public function removeStudentFromClass(ClassGroup $class, StudentProfile $student, string $status = 'dropped', ?User $actor = null): ClassGroup
    {
        return DB::transaction(function () use ($class, $student, $status, $actor) {
            $lockedStudent = StudentProfile::where('id', $student->id)->lockForUpdate()->firstOrFail();
            $lockedClass = ClassGroup::where('id', $class->id)->lockForUpdate()->firstOrFail();

            $existing = $lockedClass->students()->where('student_profile_id', $lockedStudent->id)->first();
            if (! $existing || $existing->pivot->status !== 'active') {
                throw ValidationException::withMessages([
                    'student_id' => 'Student is not actively enrolled in this class.',
                    'student_profile_id' => 'Student is not actively enrolled in this class.',
                ]);
            }

            $lockedClass->students()->updateExistingPivot($lockedStudent->id, ['status' => $status]);

            StudentEnrollment::where('student_profile_id', $lockedStudent->id)
                ->where('class_group_id', $lockedClass->id)
                ->whereIn('status', [EnrollmentStatus::ACTIVE->value, EnrollmentStatus::PENDING->value])
                ->update(array_filter([
                    'class_group_id' => null,
                    'updated_by' => $actor?->id,
                ], fn ($v) => true));

            return $this->loadDetails($lockedClass->fresh());
        });
    }

    protected function loadSummaryRelations(ClassGroup $class): ClassGroup
    {
        return $class->load([
            'program:id,department_id,code,name,level,is_active',
            'program.department:id,code,name',
            'academicYear:id,code,name,is_current,is_active',
            'semester:id,academic_year_id,code,name,is_current,is_active',
            'intake:id,academic_year_id,name,is_active',
        ])->loadCount([
            'activeStudents',
            'students',
            'teacherAssignments' => fn ($q) => $q->where('status', 'active'),
        ]);
    }

    protected function generateUniqueClassCode(?string $programCode = null): string
    {
        $prefix = strtoupper(preg_replace('/[^A-Z0-9]/i', '', (string) $programCode) ?: 'CLS');
        $prefix = substr($prefix, 0, 12);

        do {
            $candidate = "{$prefix}-".strtoupper(Str::random(5));
        } while (ClassGroup::withTrashed()->where('code', $candidate)->exists());

        return $candidate;
    }
}
