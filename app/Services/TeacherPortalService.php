<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\ClassGroup;
use App\Models\ExamPaper;
use App\Models\StudentProfile;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\UnitRegistration;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class TeacherPortalService
{
    public function __construct(protected ?ExaminationService $examinationService = null) {}

    /**
     * Resolve the authenticated user's linked teacher profile (strictly self-scoped).
     */
    public function resolveTeacher(User $user): ?TeacherProfile
    {
        return $user->teacherProfile()
            ->with(['departments:id,code,name,is_active'])
            ->first();
    }

    /**
     * Return the authorized ClassGroup IDs assigned to a teacher profile.
     *
     * @return int[]
     */
    public function getAssignedClassIds(TeacherProfile $teacher): array
    {
        return TeacherAssignment::where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->pluck('class_group_id')
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Return the authorized Unit IDs assigned to a teacher profile.
     *
     * @return int[]
     */
    public function getAssignedUnitIds(TeacherProfile $teacher): array
    {
        return TeacherAssignment::where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->pluck('unit_id')
            ->filter()
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Determine whether a student belongs to at least one class assigned to the given teacher.
     */
    public function isStudentAuthorizedForTeacher(TeacherProfile $teacher, int $studentProfileId): bool
    {
        $classIds = $this->getAssignedClassIds($teacher);
        if (empty($classIds)) {
            return false;
        }

        return DB::table('class_student')
            ->whereIn('class_group_id', $classIds)
            ->where('student_profile_id', $studentProfileId)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Part 5 — My Classes: Strictly classes genuinely assigned to the authenticated teacher.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAssignedClasses(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);

        if (! $teacher) {
            return [
                'has_profile' => false,
                'summary' => [
                    'assigned_classes_count' => 0,
                    'active_classes_count' => 0,
                    'total_students' => 0,
                    'assigned_units_count' => 0,
                ],
                'classes' => [],
                'filters' => [
                    'academic_years' => [],
                    'semesters' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'unit:id,code,name,credit_hours',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'classGroup' => fn ($q) => $q
                ->with([
                    'program:id,department_id,code,name',
                    'program.department:id,code,name',
                    'academicYear:id,code,name',
                    'semester:id,academic_year_id,code,name',
                    'intake:id,name',
                ])
                ->withCount(['students' => fn ($sq) => $sq->where('class_student.status', 'active')]),
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        $academicYearOptions = [];
        $semesterOptions = [];
        $groupedClasses = [];

        foreach ($assignments as $assignment) {
            $cls = $assignment->classGroup;
            if (! $cls) {
                continue;
            }

            $ay = $assignment->academicYear ?? $cls->academicYear;
            $sem = $assignment->semester ?? $cls->semester;

            if ($ay && ! isset($academicYearOptions[$ay->id])) {
                $academicYearOptions[$ay->id] = [
                    'id' => $ay->id,
                    'code' => $ay->code,
                    'name' => $ay->name,
                ];
            }
            if ($sem && ! isset($semesterOptions[$sem->id])) {
                $semesterOptions[$sem->id] = [
                    'id' => $sem->id,
                    'academic_year_id' => $sem->academic_year_id,
                    'code' => $sem->code,
                    'name' => $sem->name,
                ];
            }

            if (! isset($groupedClasses[$cls->id])) {
                $isActive = (bool) ($cls->is_active ?? true);
                $groupedClasses[$cls->id] = [
                    'id' => $cls->id,
                    'code' => $cls->code,
                    'name' => $cls->name,
                    'description' => $cls->description,
                    'capacity' => (int) ($cls->capacity ?? 0),
                    'students_count' => (int) ($cls->students_count ?? 0),
                    'is_active' => $isActive,
                    'assignment_status' => $isActive ? 'active' : 'inactive',
                    'program' => $cls->program ? [
                        'id' => $cls->program->id,
                        'code' => $cls->program->code,
                        'name' => $cls->program->name,
                    ] : null,
                    'department' => $cls->program?->department ? [
                        'id' => $cls->program->department->id,
                        'code' => $cls->program->department->code,
                        'name' => $cls->program->department->name,
                    ] : null,
                    'academic_year' => $ay ? [
                        'id' => $ay->id,
                        'code' => $ay->code,
                        'name' => $ay->name,
                    ] : null,
                    'semester' => $sem ? [
                        'id' => $sem->id,
                        'code' => $sem->code,
                        'name' => $sem->name,
                    ] : null,
                    'intake' => $cls->intake ? [
                        'id' => $cls->intake->id,
                        'name' => $cls->intake->name,
                    ] : null,
                    'assigned_units' => [],
                    '_ay_ids' => [],
                    '_sem_ids' => [],
                ];
            }

            if ($ay) {
                $groupedClasses[$cls->id]['_ay_ids'][] = (int) $ay->id;
            }
            if ($sem) {
                $groupedClasses[$cls->id]['_sem_ids'][] = (int) $sem->id;
            }

            if ($assignment->unit) {
                $groupedClasses[$cls->id]['assigned_units'][] = [
                    'assignment_id' => $assignment->id,
                    'unit_id' => $assignment->unit->id,
                    'unit_code' => $assignment->unit->code,
                    'unit_name' => $assignment->unit->name,
                    'credit_hours' => (int) ($assignment->unit->credit_hours ?? 0),
                    'semester_name' => $sem?->name,
                ];
            }
        }

        $allClassIds = array_keys($groupedClasses);
        $totalDistinctStudents = empty($allClassIds)
            ? 0
            : (int) DB::table('class_student')
                ->whereIn('class_group_id', $allClassIds)
                ->where('status', 'active')
                ->distinct('student_profile_id')
                ->count('student_profile_id');

        $distinctUnitIds = $assignments->pluck('unit_id')->filter()->unique()->values()->all();

        $search = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';
        $filterAyId = isset($filters['academic_year_id']) && $filters['academic_year_id'] !== '' ? (int) $filters['academic_year_id'] : null;
        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;
        $filterStatus = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : 'all';

        $filteredClasses = [];
        foreach ($groupedClasses as $entry) {
            if ($filterAyId !== null && ! in_array($filterAyId, $entry['_ay_ids'], true)) {
                continue;
            }
            if ($filterSemId !== null && ! in_array($filterSemId, $entry['_sem_ids'], true)) {
                continue;
            }
            if ($filterStatus !== '' && $filterStatus !== 'all' && $entry['assignment_status'] !== $filterStatus) {
                continue;
            }
            if ($search !== '') {
                $haystack = strtolower(
                    ($entry['code'] ?? '').' '.
                    ($entry['name'] ?? '').' '.
                    ($entry['program']['code'] ?? '').' '.
                    ($entry['program']['name'] ?? '').' '.
                    ($entry['department']['name'] ?? '')
                );
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            unset($entry['_ay_ids'], $entry['_sem_ids']);
            $filteredClasses[] = $entry;
        }

        return [
            'has_profile' => true,
            'summary' => [
                'assigned_classes_count' => count($groupedClasses),
                'active_classes_count' => collect($groupedClasses)->where('is_active', true)->count(),
                'total_students' => $totalDistinctStudents,
                'assigned_units_count' => count($distinctUnitIds),
            ],
            'classes' => array_values($filteredClasses),
            'filters' => [
                'academic_years' => array_values($academicYearOptions),
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Part 6 — My Academic Units: Strictly units linked via valid TeacherAssignment rows.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAssignedUnits(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);

        if (! $teacher) {
            return [
                'has_profile' => false,
                'summary' => [
                    'distinct_units_count' => 0,
                    'total_assignments_count' => 0,
                    'distinct_classes_count' => 0,
                    'total_credit_hours' => 0,
                ],
                'units' => [],
                'filters' => [
                    'academic_years' => [],
                    'semesters' => [],
                    'classes' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'unit:id,department_id,code,name,credit_hours,type,is_active',
            'unit.department:id,code,name',
            'classGroup' => fn ($q) => $q
                ->with(['program:id,department_id,code,name', 'program.department:id,code,name'])
                ->withCount(['students' => fn ($sq) => $sq->where('class_student.status', 'active')]),
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        $academicYearOptions = [];
        $semesterOptions = [];
        $classOptions = [];

        $search = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';
        $filterAyId = isset($filters['academic_year_id']) && $filters['academic_year_id'] !== '' ? (int) $filters['academic_year_id'] : null;
        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;
        $filterClassId = isset($filters['class_group_id']) && $filters['class_group_id'] !== '' ? (int) $filters['class_group_id'] : null;

        $filteredUnits = [];
        $distinctUnits = [];
        $distinctClassIds = [];

        foreach ($assignments as $a) {
            $unit = $a->unit;
            if (! $unit) {
                continue;
            }

            $distinctUnits[$unit->id] = (int) ($unit->credit_hours ?? 0);
            if ($a->classGroup) {
                $distinctClassIds[$a->classGroup->id] = true;
                if (! isset($classOptions[$a->classGroup->id])) {
                    $classOptions[$a->classGroup->id] = [
                        'id' => $a->classGroup->id,
                        'code' => $a->classGroup->code,
                        'name' => $a->classGroup->name,
                    ];
                }
            }
            if ($a->academicYear && ! isset($academicYearOptions[$a->academicYear->id])) {
                $academicYearOptions[$a->academicYear->id] = [
                    'id' => $a->academicYear->id,
                    'code' => $a->academicYear->code,
                    'name' => $a->academicYear->name,
                ];
            }
            if ($a->semester && ! isset($semesterOptions[$a->semester->id])) {
                $semesterOptions[$a->semester->id] = [
                    'id' => $a->semester->id,
                    'academic_year_id' => $a->semester->academic_year_id,
                    'code' => $a->semester->code,
                    'name' => $a->semester->name,
                ];
            }

            if ($filterAyId !== null && (int) $a->academic_year_id !== $filterAyId) {
                continue;
            }
            if ($filterSemId !== null && (int) $a->semester_id !== $filterSemId) {
                continue;
            }
            if ($filterClassId !== null && (int) $a->class_group_id !== $filterClassId) {
                continue;
            }

            $dept = $unit->department ?? $a->classGroup?->program?->department;
            $program = $a->classGroup?->program;

            if ($search !== '') {
                $haystack = strtolower(
                    $unit->code.' '.
                    $unit->name.' '.
                    ($program?->code ?? '').' '.
                    ($program?->name ?? '').' '.
                    ($a->classGroup?->code ?? '').' '.
                    ($a->classGroup?->name ?? '')
                );
                if (! str_contains($haystack, $search)) {
                    continue;
                }
            }

            $filteredUnits[] = [
                'assignment_id' => $a->id,
                'unit_id' => $unit->id,
                'unit_code' => $unit->code,
                'unit_name' => $unit->name,
                'credit_hours' => (int) ($unit->credit_hours ?? 0),
                'unit_type' => $unit->type ?? 'Core',
                'is_active' => (bool) ($unit->is_active ?? true),
                'department' => $dept ? [
                    'id' => $dept->id,
                    'code' => $dept->code,
                    'name' => $dept->name,
                ] : null,
                'program' => $program ? [
                    'id' => $program->id,
                    'code' => $program->code,
                    'name' => $program->name,
                ] : null,
                'class_group' => $a->classGroup ? [
                    'id' => $a->classGroup->id,
                    'code' => $a->classGroup->code,
                    'name' => $a->classGroup->name,
                    'students_count' => (int) ($a->classGroup->students_count ?? 0),
                    'is_active' => (bool) ($a->classGroup->is_active ?? true),
                ] : null,
                'academic_year' => $a->academicYear ? [
                    'id' => $a->academicYear->id,
                    'code' => $a->academicYear->code,
                    'name' => $a->academicYear->name,
                ] : null,
                'semester' => $a->semester ? [
                    'id' => $a->semester->id,
                    'code' => $a->semester->code,
                    'name' => $a->semester->name,
                ] : null,
                'assigned_at' => $a->created_at?->toIso8601String(),
            ];
        }

        return [
            'has_profile' => true,
            'summary' => [
                'distinct_units_count' => count($distinctUnits),
                'total_assignments_count' => $assignments->count(),
                'distinct_classes_count' => count($distinctClassIds),
                'total_credit_hours' => array_sum($distinctUnits),
            ],
            'units' => array_values($filteredUnits),
            'filters' => [
                'academic_years' => array_values($academicYearOptions),
                'semesters' => array_values($semesterOptions),
                'classes' => array_values($classOptions),
            ],
        ];
    }

    /**
     * Part 7 — My Students: Paginated student directory strictly scoped to the teacher's assigned classes/units.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAssignedStudents(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);
        $perPage = min(50, max(5, (int) ($filters['per_page'] ?? 15)));

        $emptyMeta = [
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => $perPage,
            'total' => 0,
            'from' => null,
            'to' => null,
        ];

        if (! $teacher) {
            return [
                'has_profile' => false,
                'summary' => [
                    'total_students' => 0,
                    'active_students' => 0,
                    'assigned_classes_count' => 0,
                ],
                'students' => [],
                'pagination' => $emptyMeta,
                'filters' => [
                    'classes' => [],
                    'units' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'classGroup:id,code,name,program_id',
            'unit:id,code,name',
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->get();

        $assignedClassIds = $assignments->pluck('class_group_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();
        $assignedUnitIds = $assignments->pluck('unit_id')->filter()->unique()->map(fn ($id) => (int) $id)->values()->all();

        $classOptions = [];
        $unitOptions = [];
        foreach ($assignments as $a) {
            if ($a->classGroup && ! isset($classOptions[$a->classGroup->id])) {
                $classOptions[$a->classGroup->id] = [
                    'id' => $a->classGroup->id,
                    'code' => $a->classGroup->code,
                    'name' => $a->classGroup->name,
                ];
            }
            if ($a->unit && ! isset($unitOptions[$a->unit->id])) {
                $unitOptions[$a->unit->id] = [
                    'id' => $a->unit->id,
                    'code' => $a->unit->code,
                    'name' => $a->unit->name,
                ];
            }
        }

        if (empty($assignedClassIds)) {
            return [
                'has_profile' => true,
                'summary' => [
                    'total_students' => 0,
                    'active_students' => 0,
                    'assigned_classes_count' => 0,
                ],
                'students' => [],
                'pagination' => $emptyMeta,
                'filters' => [
                    'classes' => [],
                    'units' => [],
                ],
            ];
        }

        // Security: Reject or empty-scope if client passes a class_group_id or unit_id outside teacher's assignments
        $filterClassId = isset($filters['class_group_id']) && $filters['class_group_id'] !== '' ? (int) $filters['class_group_id'] : null;
        $filterUnitId = isset($filters['unit_id']) && $filters['unit_id'] !== '' ? (int) $filters['unit_id'] : null;

        $scopedClassIds = $assignedClassIds;
        if ($filterClassId !== null) {
            if (! in_array($filterClassId, $assignedClassIds, true)) {
                return [
                    'has_profile' => true,
                    'summary' => [
                        'total_students' => 0,
                        'active_students' => 0,
                        'assigned_classes_count' => count($assignedClassIds),
                    ],
                    'students' => [],
                    'pagination' => $emptyMeta,
                    'filters' => [
                        'classes' => array_values($classOptions),
                        'units' => array_values($unitOptions),
                    ],
                ];
            }
            $scopedClassIds = [$filterClassId];
        }

        if ($filterUnitId !== null) {
            if (! in_array($filterUnitId, $assignedUnitIds, true)) {
                return [
                    'has_profile' => true,
                    'summary' => [
                        'total_students' => 0,
                        'active_students' => 0,
                        'assigned_classes_count' => count($assignedClassIds),
                    ],
                    'students' => [],
                    'pagination' => $emptyMeta,
                    'filters' => [
                        'classes' => array_values($classOptions),
                        'units' => array_values($unitOptions),
                    ],
                ];
            }
            $unitClassIds = $assignments
                ->where('unit_id', $filterUnitId)
                ->pluck('class_group_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();
            $scopedClassIds = array_values(array_intersect($scopedClassIds, $unitClassIds));
        }

        $totalAcrossAssigned = StudentProfile::whereHas('classes', fn ($q) => $q->whereIn('classes.id', $assignedClassIds)->where('class_student.status', 'active'))->count();
        $activeAcrossAssigned = StudentProfile::where('status', 'active')
            ->whereHas('classes', fn ($q) => $q->whereIn('classes.id', $assignedClassIds)->where('class_student.status', 'active'))
            ->count();

        if (empty($scopedClassIds)) {
            return [
                'has_profile' => true,
                'summary' => [
                    'total_students' => $totalAcrossAssigned,
                    'active_students' => $activeAcrossAssigned,
                    'assigned_classes_count' => count($assignedClassIds),
                ],
                'students' => [],
                'pagination' => $emptyMeta,
                'filters' => [
                    'classes' => array_values($classOptions),
                    'units' => array_values($unitOptions),
                ],
            ];
        }

        $query = StudentProfile::with([
            'user:id,name,email,is_active',
            'program:id,department_id,code,name',
            'program.department:id,code,name',
            'intake:id,name',
            'classes' => fn ($q) => $q->whereIn('classes.id', $assignedClassIds)->where('class_student.status', 'active')->select('classes.id', 'classes.code', 'classes.name'),
        ])->whereHas('classes', fn ($q) => $q->whereIn('classes.id', $scopedClassIds)->where('class_student.status', 'active'));

        $search = isset($filters['search']) ? trim((string) $filters['search']) : '';
        if ($search !== '') {
            $query->where(function ($sq) use ($search) {
                $sq->where('admission_number', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            });
        }

        $status = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        if ($status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $paginator = $query->orderBy('admission_number')->paginate($perPage);

        $students = collect($paginator->items())->map(fn (StudentProfile $st) => [
            'id' => $st->id,
            'admission_number' => $st->admission_number,
            'full_name' => trim($st->first_name.' '.$st->last_name) ?: ($st->user?->name ?? 'Student'),
            'email' => $st->user?->email,
            'gender' => $st->gender,
            'status' => $st->status instanceof \BackedEnum ? $st->status->value : (string) $st->status,
            'program' => $st->program ? [
                'id' => $st->program->id,
                'code' => $st->program->code,
                'name' => $st->program->name,
            ] : null,
            'department' => $st->program?->department ? [
                'id' => $st->program->department->id,
                'code' => $st->program->department->code,
                'name' => $st->program->department->name,
            ] : null,
            'intake' => $st->intake?->name,
            'classes' => $st->classes->map(fn (ClassGroup $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'enrollment_status' => $c->pivot?->status ?? 'active',
            ])->values()->all(),
        ])->values()->all();

        return [
            'has_profile' => true,
            'summary' => [
                'total_students' => $totalAcrossAssigned,
                'active_students' => $activeAcrossAssigned,
                'assigned_classes_count' => count($assignedClassIds),
            ],
            'students' => $students,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'filters' => [
                'classes' => array_values($classOptions),
                'units' => array_values($unitOptions),
            ],
        ];
    }

    /**
     * Part 7 — Authorized Student Detail View: STRICTLY rejects students outside the teacher's assignments.
     *
     * @return array<string, mixed>|null
     */
    public function getAuthorizedStudentDetail(User $user, StudentProfile $student): ?array
    {
        $teacher = $this->resolveTeacher($user);
        if (! $teacher || ! $this->isStudentAuthorizedForTeacher($teacher, (int) $student->id)) {
            return null;
        }

        $assignments = TeacherAssignment::with(['unit:id,code,name', 'classGroup:id,code,name'])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->get();

        $assignedClassIds = $assignments->pluck('class_group_id')->filter()->unique()->values()->all();
        $assignedUnitIds = $assignments->pluck('unit_id')->filter()->unique()->values()->all();
        $assignmentIds = $assignments->pluck('id')->all();

        $student->load([
            'user:id,name,email,is_active',
            'program:id,department_id,code,name,level',
            'program.department:id,code,name',
            'intake:id,name',
            'classes' => fn ($q) => $q
                ->whereIn('classes.id', $assignedClassIds)
                ->where('class_student.status', 'active')
                ->with(['academicYear:id,code,name', 'semester:id,code,name']),
        ]);

        // Registered units strictly intersecting this teacher's assigned units
        $registeredUnits = empty($assignedUnitIds)
            ? []
            : UnitRegistration::with([
                'semester:id,code,name',
                'items' => fn ($q) => $q->whereIn('unit_id', $assignedUnitIds)->with('unit:id,code,name,credit_hours'),
            ])
                ->where('student_profile_id', $student->id)
                ->orderByDesc('id')
                ->get()
                ->flatMap(fn (UnitRegistration $reg) => $reg->items->map(fn ($item) => [
                    'unit_id' => $item->unit_id,
                    'unit_code' => $item->unit?->code ?? 'N/A',
                    'unit_name' => $item->unit?->name ?? 'N/A',
                    'credit_hours' => (int) ($item->unit?->credit_hours ?? 0),
                    'semester_name' => $reg->semester?->name,
                    'registration_status' => (string) $reg->status,
                    'item_status' => (string) $item->status,
                ]))
                ->values()
                ->all();

        // Attendance strictly within this teacher's own sessions
        $teacherSessionIds = empty($assignmentIds)
            ? []
            : AttendanceSession::whereIn('teacher_assignment_id', $assignmentIds)->pluck('id')->all();

        $attCounts = empty($teacherSessionIds)
            ? []
            : AttendanceRecord::select('status', DB::raw('COUNT(*) as total'))
                ->where('student_profile_id', $student->id)
                ->whereIn('attendance_session_id', $teacherSessionIds)
                ->groupBy('status')
                ->pluck('total', 'status')
                ->all();

        $present = (int) ($attCounts['present'] ?? 0);
        $late = (int) ($attCounts['late'] ?? 0);
        $excused = (int) ($attCounts['excused'] ?? 0);
        $absent = (int) ($attCounts['absent'] ?? 0);
        $attTotal = $present + $late + $excused + $absent;
        $attDenom = $present + $late + $absent;
        $attRate = $attDenom > 0 ? round((($present + $late) / $attDenom) * 100, 1) : ($attTotal > 0 ? 100.0 : 0.0);

        // Coursework strictly within this teacher's assessments
        $courseworkScores = empty($assignmentIds)
            ? []
            : AssessmentScore::with(['assessment.assessmentType:id,name', 'assessment.teacherAssignment.unit:id,code,name'])
                ->where('student_profile_id', $student->id)
                ->whereHas('assessment', fn ($q) => $q->whereIn('teacher_assignment_id', $assignmentIds))
                ->orderByDesc('updated_at')
                ->get()
                ->map(fn (AssessmentScore $sc) => [
                    'id' => $sc->id,
                    'title' => $sc->assessment?->title ?? 'Assessment',
                    'type' => $sc->assessment?->assessmentType?->name ?? 'Coursework',
                    'unit_code' => $sc->assessment?->teacherAssignment?->unit?->code ?? 'N/A',
                    'score' => round((float) $sc->score, 2),
                    'max_score' => round((float) ($sc->assessment?->max_score ?? 100), 2),
                    'status' => $sc->assessment?->status ?? 'draft',
                ])
                ->values()
                ->all();

        // Published exam results strictly for this teacher's assigned units
        $publishedResults = empty($assignedUnitIds)
            ? []
            : StudentUnitResult::with(['unit:id,code,name', 'semester:id,code,name'])
                ->where('student_profile_id', $student->id)
                ->whereIn('unit_id', $assignedUnitIds)
                ->where('is_published', true)
                ->orderByDesc('semester_id')
                ->get()
                ->map(fn (StudentUnitResult $r) => [
                    'id' => $r->id,
                    'unit_code' => $r->unit?->code ?? 'N/A',
                    'unit_name' => $r->unit?->name ?? 'N/A',
                    'semester_name' => $r->semester?->name ?? 'N/A',
                    'total_score' => round((float) $r->total_score, 2),
                    'grade' => $r->grade,
                    'result_status' => $r->result_status,
                ])
                ->values()
                ->all();

        return [
            'id' => $student->id,
            'admission_number' => $student->admission_number,
            'full_name' => trim($student->first_name.' '.$student->last_name) ?: ($student->user?->name ?? 'Student'),
            'email' => $student->user?->email,
            'gender' => $student->gender,
            'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
            'program' => $student->program ? [
                'id' => $student->program->id,
                'code' => $student->program->code,
                'name' => $student->program->name,
                'level' => $student->program->level,
            ] : null,
            'department' => $student->program?->department ? [
                'id' => $student->program->department->id,
                'code' => $student->program->department->code,
                'name' => $student->program->department->name,
            ] : null,
            'intake' => $student->intake?->name,
            'assigned_classes' => $student->classes->map(fn (ClassGroup $c) => [
                'id' => $c->id,
                'code' => $c->code,
                'name' => $c->name,
                'academic_year' => $c->academicYear?->name,
                'semester' => $c->semester?->name,
                'enrollment_status' => $c->pivot?->status ?? 'active',
            ])->values()->all(),
            'registered_units' => $registeredUnits,
            'attendance_summary' => [
                'total_sessions' => $attTotal,
                'present' => $present,
                'late' => $late,
                'excused' => $excused,
                'absent' => $absent,
                'attendance_rate' => $attRate,
            ],
            'coursework' => $courseworkScores,
            'published_results' => $publishedResults,
        ];
    }

    /**
     * Part 8 — Teaching Responsibilities: Factual teaching assignments, real DB workload counts & schedule.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getTeachingResponsibilities(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);

        if (! $teacher) {
            return [
                'has_profile' => false,
                'teacher' => [
                    'employee_number' => $user->username,
                    'full_name' => $user->name ?: $user->username,
                    'status' => $user->is_active ? 'active' : 'inactive',
                    'departments' => [],
                ],
                'summary' => [
                    'total_assignments' => 0,
                    'distinct_units' => 0,
                    'distinct_classes' => 0,
                    'total_students' => 0,
                    'total_credit_hours' => 0,
                    'scheduled_sessions_count' => 0,
                ],
                'responsibilities' => [],
                'schedule' => [],
                'filters' => [
                    'academic_years' => [],
                    'semesters' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'unit:id,department_id,code,name,credit_hours,type,is_active',
            'unit.department:id,code,name',
            'classGroup' => fn ($q) => $q
                ->with(['program:id,department_id,code,name', 'program.department:id,code,name'])
                ->withCount(['students' => fn ($sq) => $sq->where('class_student.status', 'active')]),
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->orderByDesc('id')
            ->get();

        $assignmentIds = $assignments->pluck('id')->all();
        $classIds = $assignments->pluck('class_group_id')->filter()->unique()->values()->all();

        $totalDistinctStudents = empty($classIds)
            ? 0
            : (int) DB::table('class_student')
                ->whereIn('class_group_id', $classIds)
                ->where('status', 'active')
                ->distinct('student_profile_id')
                ->count('student_profile_id');

        // Real DB counts per assignment (attendance sessions, assessments, timetable slots)
        $sessionCounts = empty($assignmentIds)
            ? []
            : AttendanceSession::select('teacher_assignment_id', DB::raw('COUNT(*) as total'))
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->groupBy('teacher_assignment_id')
                ->pluck('total', 'teacher_assignment_id')
                ->all();

        $assessmentCounts = empty($assignmentIds)
            ? []
            : Assessment::select('teacher_assignment_id', DB::raw('COUNT(*) as total'))
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->groupBy('teacher_assignment_id')
                ->pluck('total', 'teacher_assignment_id')
                ->all();

        $timetableEntries = empty($assignmentIds)
            ? collect()
            : TimetableEntry::with(['room:id,name', 'teacherAssignment.unit:id,code,name', 'teacherAssignment.classGroup:id,code,name'])
                ->published()
                ->whereIn('teacher_assignment_id', $assignmentIds)
                ->orderBy('day_of_week')
                ->orderBy('start_time')
                ->get();

        $slotsPerAssignment = $timetableEntries->groupBy('teacher_assignment_id')->map->count()->all();

        $academicYearOptions = [];
        $semesterOptions = [];
        $distinctUnits = [];

        foreach ($assignments as $a) {
            if ($a->unit) {
                $distinctUnits[$a->unit->id] = (int) ($a->unit->credit_hours ?? 0);
            }
            if ($a->academicYear && ! isset($academicYearOptions[$a->academicYear->id])) {
                $academicYearOptions[$a->academicYear->id] = [
                    'id' => $a->academicYear->id,
                    'code' => $a->academicYear->code,
                    'name' => $a->academicYear->name,
                ];
            }
            if ($a->semester && ! isset($semesterOptions[$a->semester->id])) {
                $semesterOptions[$a->semester->id] = [
                    'id' => $a->semester->id,
                    'academic_year_id' => $a->semester->academic_year_id,
                    'code' => $a->semester->code,
                    'name' => $a->semester->name,
                ];
            }
        }

        $filterAyId = isset($filters['academic_year_id']) && $filters['academic_year_id'] !== '' ? (int) $filters['academic_year_id'] : null;
        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;

        $filteredAssignments = $assignments
            ->filter(function (TeacherAssignment $a) use ($filterAyId, $filterSemId) {
                if ($filterAyId !== null && (int) $a->academic_year_id !== $filterAyId) {
                    return false;
                }
                if ($filterSemId !== null && (int) $a->semester_id !== $filterSemId) {
                    return false;
                }

                return true;
            })
            ->values();

        $filteredAssignmentIds = $filteredAssignments->pluck('id')->all();
        $filteredClassIds = $filteredAssignments->pluck('class_group_id')->filter()->unique()->values()->all();
        $filteredDistinctUnits = [];
        foreach ($filteredAssignments as $fa) {
            if ($fa->unit) {
                $filteredDistinctUnits[$fa->unit->id] = (int) ($fa->unit->credit_hours ?? 0);
            }
        }
        $filteredStudentsCount = empty($filteredClassIds)
            ? 0
            : (int) DB::table('class_student')
                ->whereIn('class_group_id', $filteredClassIds)
                ->where('status', 'active')
                ->distinct('student_profile_id')
                ->count('student_profile_id');

        $filteredTimetableEntries = $timetableEntries
            ->filter(fn (TimetableEntry $entry) => in_array($entry->teacher_assignment_id, $filteredAssignmentIds, true))
            ->values();

        $formattedResponsibilities = $filteredAssignments
            ->map(function (TeacherAssignment $a) use ($sessionCounts, $assessmentCounts, $slotsPerAssignment) {
                $isActive = (bool) (($a->classGroup?->is_active ?? true) && ($a->unit?->is_active ?? true));
                $dept = $a->unit?->department ?? $a->classGroup?->program?->department;

                return [
                    'id' => $a->id,
                    'unit' => $a->unit ? [
                        'id' => $a->unit->id,
                        'code' => $a->unit->code,
                        'name' => $a->unit->name,
                        'credit_hours' => (int) ($a->unit->credit_hours ?? 0),
                        'type' => $a->unit->type ?? 'Core',
                    ] : null,
                    'class_group' => $a->classGroup ? [
                        'id' => $a->classGroup->id,
                        'code' => $a->classGroup->code,
                        'name' => $a->classGroup->name,
                        'students_count' => (int) ($a->classGroup->students_count ?? 0),
                    ] : null,
                    'program' => $a->classGroup?->program ? [
                        'id' => $a->classGroup->program->id,
                        'code' => $a->classGroup->program->code,
                        'name' => $a->classGroup->program->name,
                    ] : null,
                    'department' => $dept ? [
                        'id' => $dept->id,
                        'code' => $dept->code,
                        'name' => $dept->name,
                    ] : null,
                    'academic_year' => $a->academicYear ? [
                        'id' => $a->academicYear->id,
                        'code' => $a->academicYear->code,
                        'name' => $a->academicYear->name,
                    ] : null,
                    'semester' => $a->semester ? [
                        'id' => $a->semester->id,
                        'code' => $a->semester->code,
                        'name' => $a->semester->name,
                    ] : null,
                    'status' => $isActive ? 'active' : 'inactive',
                    'attendance_sessions_count' => (int) ($sessionCounts[$a->id] ?? 0),
                    'assessments_count' => (int) ($assessmentCounts[$a->id] ?? 0),
                    'timetable_slots_count' => (int) ($slotsPerAssignment[$a->id] ?? 0),
                    'assigned_at' => $a->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();

        $dayNames = [
            1 => 'Monday',
            2 => 'Tuesday',
            3 => 'Wednesday',
            4 => 'Thursday',
            5 => 'Friday',
            6 => 'Saturday',
            7 => 'Sunday',
        ];

        $formattedSchedule = $filteredTimetableEntries->map(fn (TimetableEntry $entry) => [
            'id' => $entry->id,
            'day_of_week' => $dayNames[(int) $entry->day_of_week] ?? (string) $entry->day_of_week,
            'start_time' => $entry->start_time ? substr((string) $entry->start_time, 0, 5) : null,
            'end_time' => $entry->end_time ? substr((string) $entry->end_time, 0, 5) : null,
            'type' => $entry->type,
            'room' => $entry->room?->name ?? 'TBD',
            'unit_code' => $entry->teacherAssignment?->unit?->code ?? 'N/A',
            'unit_name' => $entry->teacherAssignment?->unit?->name ?? '',
            'class_code' => $entry->teacherAssignment?->classGroup?->code,
            'class_name' => $entry->teacherAssignment?->classGroup?->name ?? 'N/A',
        ])->values()->all();

        return [
            'has_profile' => true,
            'teacher' => [
                'id' => $teacher->id,
                'employee_number' => $teacher->employee_number,
                'full_name' => trim($teacher->first_name.' '.$teacher->last_name),
                'status' => $teacher->status instanceof \BackedEnum ? $teacher->status->value : (string) $teacher->status,
                'hire_date' => $teacher->hire_date?->format('Y-m-d'),
                'departments' => $teacher->departments->map(fn ($d) => [
                    'id' => $d->id,
                    'code' => $d->code,
                    'name' => $d->name,
                ])->values()->all(),
            ],
            'summary' => [
                'total_assignments' => $filteredAssignments->count(),
                'distinct_units' => count($filteredDistinctUnits),
                'distinct_classes' => count($filteredClassIds),
                'total_students' => $filteredStudentsCount,
                'total_credit_hours' => array_sum($filteredDistinctUnits),
                'scheduled_sessions_count' => $filteredTimetableEntries->count(),
            ],
            'responsibilities' => $formattedResponsibilities,
            'schedule' => $formattedSchedule,
            'filters' => [
                'academic_years' => array_values($academicYearOptions),
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Part 9 — Teacher Academic Records: Read-only coursework, strictly published results & student progress
     * strictly scoped to the authenticated teacher's assigned classes & units.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAcademicRecords(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);

        if (! $teacher) {
            return [
                'has_profile' => false,
                'summary' => [
                    'assessments_count' => 0,
                    'published_assessments_count' => 0,
                    'published_results_count' => 0,
                    'students_covered_count' => 0,
                ],
                'coursework' => [],
                'published_results' => [],
                'student_progress' => [],
                'filters' => [
                    'classes' => [],
                    'units' => [],
                    'semesters' => [],
                ],
            ];
        }

        $assignments = TeacherAssignment::with([
            'unit:id,code,name',
            'classGroup:id,code,name',
            'semester:id,academic_year_id,code,name',
            'semester.academicYear:id,code,name',
        ])
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->get();

        $classOptions = [];
        $unitOptions = [];
        $semesterOptions = [];

        foreach ($assignments as $a) {
            if ($a->classGroup && ! isset($classOptions[$a->classGroup->id])) {
                $classOptions[$a->classGroup->id] = [
                    'id' => $a->classGroup->id,
                    'code' => $a->classGroup->code,
                    'name' => $a->classGroup->name,
                ];
            }
            if ($a->unit && ! isset($unitOptions[$a->unit->id])) {
                $unitOptions[$a->unit->id] = [
                    'id' => $a->unit->id,
                    'code' => $a->unit->code,
                    'name' => $a->unit->name,
                ];
            }
            if ($a->semester && ! isset($semesterOptions[$a->semester->id])) {
                $semesterOptions[$a->semester->id] = [
                    'id' => $a->semester->id,
                    'code' => $a->semester->code,
                    'name' => $a->semester->name,
                    'academic_year_name' => $a->semester->academicYear?->name,
                ];
            }
        }

        $filterClassId = isset($filters['class_group_id']) && $filters['class_group_id'] !== '' ? (int) $filters['class_group_id'] : null;
        $filterUnitId = isset($filters['unit_id']) && $filters['unit_id'] !== '' ? (int) $filters['unit_id'] : null;
        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;

        // Filter assignments strictly within this teacher's own authorized allocations
        $scopedAssignments = $assignments->filter(function (TeacherAssignment $a) use ($filterClassId, $filterUnitId, $filterSemId) {
            if ($filterClassId !== null && (int) $a->class_group_id !== $filterClassId) {
                return false;
            }
            if ($filterUnitId !== null && (int) $a->unit_id !== $filterUnitId) {
                return false;
            }
            if ($filterSemId !== null && (int) $a->semester_id !== $filterSemId) {
                return false;
            }

            return true;
        });

        $scopedAssignmentIds = $scopedAssignments->pluck('id')->all();
        $scopedClassIds = $scopedAssignments->pluck('class_group_id')->filter()->unique()->values()->all();
        $scopedUnitIds = $scopedAssignments->pluck('unit_id')->filter()->unique()->values()->all();

        $authorizedStudentIds = empty($scopedClassIds)
            ? []
            : DB::table('class_student')
                ->whereIn('class_group_id', $scopedClassIds)
                ->where('status', 'active')
                ->pluck('student_profile_id')
                ->unique()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

        // 1. Coursework assessments for this teacher's assignments
        $assessments = empty($scopedAssignmentIds)
            ? collect()
            : Assessment::with([
                'assessmentType:id,name',
                'teacherAssignment.unit:id,code,name',
                'teacherAssignment.classGroup:id,code,name',
                'teacherAssignment.semester:id,code,name',
            ])
                ->withCount('scores')
                ->withAvg('scores', 'score')
                ->whereIn('teacher_assignment_id', $scopedAssignmentIds)
                ->orderByDesc('due_date')
                ->orderByDesc('id')
                ->get();

        $formattedCoursework = $assessments->map(fn (Assessment $a) => [
            'id' => $a->id,
            'title' => $a->title,
            'assessment_type' => $a->assessmentType?->name ?? 'Coursework',
            'unit_code' => $a->teacherAssignment?->unit?->code ?? 'N/A',
            'unit_name' => $a->teacherAssignment?->unit?->name ?? 'N/A',
            'class_code' => $a->teacherAssignment?->classGroup?->code,
            'class_name' => $a->teacherAssignment?->classGroup?->name ?? 'N/A',
            'semester_name' => $a->teacherAssignment?->semester?->name ?? 'N/A',
            'max_score' => round((float) $a->max_score, 2),
            'weight' => round((float) $a->weight, 2),
            'due_date' => $a->due_date?->format('Y-m-d'),
            'status' => $a->status,
            'scores_count' => (int) ($a->scores_count ?? 0),
            'average_score' => $a->scores_avg_score !== null ? round((float) $a->scores_avg_score, 2) : null,
        ])->values()->all();

        // 2. Officially published exam/unit results ONLY — strictly excludes unpublished results & outside students/units
        $publishedResultsQuery = (empty($authorizedStudentIds) || empty($scopedUnitIds))
            ? collect()
            : StudentUnitResult::with([
                'studentProfile:id,admission_number,first_name,last_name',
                'unit:id,code,name',
                'semester:id,academic_year_id,code,name',
                'semester.academicYear:id,code,name',
            ])
                ->whereIn('student_profile_id', $authorizedStudentIds)
                ->whereIn('unit_id', $scopedUnitIds)
                ->where('is_published', true)
                ->when($filterSemId !== null, fn ($q) => $q->where('semester_id', $filterSemId))
                ->orderByDesc('semester_id')
                ->orderBy('unit_id')
                ->get();

        $formattedPublishedResults = $publishedResultsQuery->map(fn (StudentUnitResult $r) => [
            'id' => $r->id,
            'student_id' => $r->student_profile_id,
            'admission_number' => $r->studentProfile?->admission_number ?? 'N/A',
            'student_name' => trim(($r->studentProfile?->first_name ?? '').' '.($r->studentProfile?->last_name ?? '')) ?: 'Student',
            'unit_code' => $r->unit?->code ?? 'N/A',
            'unit_name' => $r->unit?->name ?? 'N/A',
            'semester_name' => $r->semester?->name ?? 'N/A',
            'academic_year_name' => $r->semester?->academicYear?->name ?? 'N/A',
            'coursework_score' => round((float) $r->coursework_score, 2),
            'exam_score' => round((float) $r->exam_score, 2),
            'total_score' => round((float) $r->total_score, 2),
            'grade' => $r->grade,
            'result_status' => $r->result_status,
        ])->values()->all();

        // 3. Student Academic Progress across this teacher's scoped classes/units
        $studentProgress = [];
        if (! empty($authorizedStudentIds)) {
            $students = StudentProfile::with([
                'classes' => fn ($q) => $q->whereIn('classes.id', $scopedClassIds)->where('class_student.status', 'active')->select('classes.id', 'classes.code', 'classes.name'),
            ])
                ->whereIn('id', $authorizedStudentIds)
                ->orderBy('admission_number')
                ->limit(100)
                ->get();

            $scopedSessionIds = empty($scopedAssignmentIds)
                ? []
                : AttendanceSession::whereIn('teacher_assignment_id', $scopedAssignmentIds)->pluck('id')->all();

            $attRows = empty($scopedSessionIds)
                ? collect()
                : AttendanceRecord::whereIn('attendance_session_id', $scopedSessionIds)
                    ->whereIn('student_profile_id', $authorizedStudentIds)
                    ->get()
                    ->groupBy('student_profile_id');

            $scoreRows = empty($scopedAssignmentIds)
                ? collect()
                : AssessmentScore::with('assessment:id,max_score,status')
                    ->whereIn('student_profile_id', $authorizedStudentIds)
                    ->whereHas('assessment', fn ($q) => $q->whereIn('teacher_assignment_id', $scopedAssignmentIds))
                    ->get()
                    ->groupBy('student_profile_id');

            $publishedByStudent = $publishedResultsQuery->groupBy('student_profile_id');

            foreach ($students as $st) {
                $stAtt = $attRows->get($st->id, collect());
                $p = $stAtt->where('status', 'present')->count();
                $l = $stAtt->where('status', 'late')->count();
                $a = $stAtt->where('status', 'absent')->count();
                $denom = $p + $l + $a;
                $attRate = $denom > 0 ? round((($p + $l) / $denom) * 100, 1) : ($stAtt->count() > 0 ? 100.0 : null);

                $stScores = $scoreRows->get($st->id, collect());
                $avgPct = null;
                if ($stScores->count() > 0) {
                    $pcts = $stScores->map(function (AssessmentScore $sc) {
                        $max = (float) ($sc->assessment?->max_score ?? 0);

                        return $max > 0 ? ((float) $sc->score / $max) * 100 : 0.0;
                    });
                    $avgPct = round((float) $pcts->avg(), 1);
                }

                $stPub = $publishedByStudent->get($st->id, collect());

                $studentProgress[] = [
                    'student_id' => $st->id,
                    'admission_number' => $st->admission_number,
                    'student_name' => trim($st->first_name.' '.$st->last_name),
                    'status' => $st->status instanceof \BackedEnum ? $st->status->value : (string) $st->status,
                    'classes' => $st->classes->map(fn ($c) => $c->code ?: $c->name)->values()->all(),
                    'attendance_sessions' => $stAtt->count(),
                    'attendance_rate' => $attRate,
                    'graded_coursework_count' => $stScores->count(),
                    'coursework_avg_percent' => $avgPct,
                    'published_units_count' => $stPub->count(),
                    'latest_published_grade' => $stPub->first()?->grade,
                ];
            }
        }

        return [
            'has_profile' => true,
            'summary' => [
                'assessments_count' => $assessments->count(),
                'published_assessments_count' => $assessments->whereIn('status', ['published', 'locked'])->count(),
                'published_results_count' => count($formattedPublishedResults),
                'students_covered_count' => count($authorizedStudentIds),
            ],
            'coursework' => $formattedCoursework,
            'published_results' => $formattedPublishedResults,
            'student_progress' => $studentProgress,
            'filters' => [
                'classes' => array_values($classOptions),
                'units' => array_values($unitOptions),
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Stage 8.1: Examination schedule strictly scoped to teacher's active assignments or invigilation duty.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getExaminations(User $user, array $filters = []): array
    {
        $teacher = $this->resolveTeacher($user);
        if (! $teacher) {
            return [
                'has_profile' => false,
                'summary' => ['total' => 0, 'upcoming' => 0, 'invigilating' => 0],
                'examinations' => [],
            ];
        }

        $assignments = TeacherAssignment::query()
            ->where('teacher_profile_id', $teacher->id)
            ->where('status', 'active')
            ->get(['unit_id', 'semester_id', 'class_group_id']);

        $query = ExamPaper::query()
            ->with([
                'examPeriod.academicYear',
                'examPeriod.semester',
                'program:id,code,name',
                'unit:id,code,name',
                'classGroup:id,code,name',
                'room:id,name,type,capacity',
                'marks:id,exam_paper_id,student_profile_id,score,is_absent,irregularity_reported,entry_status,deleted_at',
            ])
            ->where('status', '!=', 'draft')
            ->where(function ($outer) use ($teacher, $assignments) {
                $outer->where('invigilator_id', $teacher->id);
                foreach ($assignments as $asgn) {
                    $outer->orWhere(function ($sub) use ($asgn) {
                        $sub->where('unit_id', $asgn->unit_id)
                            ->where(function ($termScope) use ($asgn) {
                                $termScope->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $asgn->semester_id))
                                    ->orWhere(function ($remScope) use ($asgn) {
                                        $remScope->whereIn('exam_type', ['supplementary', 'special', 'retake'])
                                            ->whereExists(function ($ex) use ($asgn) {
                                                $ex->select(DB::raw(1))
                                                    ->from('supplementary_special_exams as sse')
                                                    ->whereNull('sse.deleted_at')
                                                    ->where('sse.approval_status', 'approved')
                                                    ->where('sse.semester_id', $asgn->semester_id)
                                                    ->whereColumn('sse.unit_id', 'exam_papers.unit_id')
                                                    ->whereColumn('sse.exam_type', 'exam_papers.exam_type')
                                                    ->where(function ($link) {
                                                        $link->whereColumn('sse.exam_paper_id', 'exam_papers.id')
                                                            ->orWhere(function ($unlink) {
                                                                $unlink->whereNull('sse.exam_paper_id')
                                                                    ->whereColumn('sse.exam_period_id', 'exam_papers.exam_period_id');
                                                            });
                                                    });
                                            });
                                    });
                            })
                            ->where(function ($cq) use ($asgn) {
                                $cq->whereNull('class_group_id')
                                    ->orWhere('class_group_id', $asgn->class_group_id);
                            });
                    });
                }
            });

        if (! empty($filters['semester_id'])) {
            $semId = (int) $filters['semester_id'];
            $query->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $semId));
        }

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }

        $papers = $query->orderByRaw('CASE WHEN exam_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->get();

        $examService = $this->examinationService ?? app(ExaminationService::class);
        $examService->attachMarksSummaries($papers);

        $taughtPairs = $assignments->mapWithKeys(fn (TeacherAssignment $a) => [$a->unit_id.':'.$a->semester_id => true]);
        $taughtUnitIds = $assignments->pluck('unit_id')->map(fn ($id) => (int) $id)->unique()->all();
        $today = now()->toDateString();
        $canEnterMarkPerm = $user->hasAnyPermission(['examinations.enter_marks', 'exams.enter_marks']);

        $formatted = $papers->map(function (ExamPaper $paper) use ($teacher, $taughtPairs, $taughtUnitIds, $today, $canEnterMarkPerm, $examService) {
            $semId = $paper->examPeriod?->semester_id;
            $isTeaching = ($semId ? $taughtPairs->has($paper->unit_id.':'.$semId) : false)
                || ($paper->typeEnum()->isRemedial() && in_array((int) $paper->unit_id, $taughtUnitIds, true));
            $isInvigilating = (int) $paper->invigilator_id === (int) $teacher->id;
            $statusEnum = $paper->statusEnum();
            $status = $statusEnum->value;
            $marksSummary = $paper->getAttribute('computed_marks_summary') ?? $examService->buildMarksSummary($paper);

            return [
                'id' => $paper->id,
                'reference_number' => $paper->reference_number,
                'title' => $paper->title ?: ($paper->unit?->code.' - '.$paper->unit?->name),
                'exam_type' => $paper->typeEnum()->value,
                'exam_type_label' => $paper->typeEnum()->label(),
                'exam_period' => $paper->examPeriod?->name,
                'academic_year' => $paper->examPeriod?->academicYear?->name,
                'semester' => $paper->examPeriod?->semester?->name,
                'program' => $paper->program ? ['id' => $paper->program->id, 'code' => $paper->program->code, 'name' => $paper->program->name] : null,
                'unit' => $paper->unit ? ['id' => $paper->unit->id, 'code' => $paper->unit->code, 'name' => $paper->unit->name] : null,
                'class_group' => $paper->classGroup ? ['id' => $paper->classGroup->id, 'code' => $paper->classGroup->code, 'name' => $paper->classGroup->name] : null,
                'exam_date' => $paper->exam_date?->format('Y-m-d'),
                'start_time' => $paper->start_time ? substr((string) $paper->start_time, 0, 5) : null,
                'end_time' => $paper->end_time ? substr((string) $paper->end_time, 0, 5) : null,
                'duration_minutes' => $paper->duration_minutes,
                'venue' => $paper->venue ?: $paper->room?->name,
                'room_capacity' => $paper->room?->capacity,
                'max_score' => $paper->max_score,
                'weight' => $paper->weight,
                'instructions' => $paper->instructions,
                'status' => $status,
                'status_label' => $statusEnum->label(),
                'cancellation_reason' => $paper->cancellation_reason,
                'is_upcoming' => $paper->exam_date && $paper->exam_date->format('Y-m-d') >= $today && $status !== 'cancelled',
                'is_open_for_marks' => $statusEnum->isOpenForMarksEntry(),
                'can_enter_marks' => $canEnterMarkPerm && $isTeaching && $statusEnum->isOpenForMarksEntry(),
                'marks_summary' => $marksSummary,
                'roles' => array_values(array_filter([
                    $isTeaching ? 'Subject Lecturer' : null,
                    $isInvigilating ? 'Assigned Invigilator' : null,
                ])),
            ];
        })->values();

        return [
            'has_profile' => true,
            'summary' => [
                'total' => $formatted->count(),
                'upcoming' => $formatted->where('is_upcoming', true)->count(),
                'invigilating' => $formatted->filter(fn ($item) => in_array('Assigned Invigilator', $item['roles'], true))->count(),
            ],
            'examinations' => $formatted->all(),
        ];
    }
}
