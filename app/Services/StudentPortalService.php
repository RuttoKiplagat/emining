<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\FeeType;
use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentVerificationStatus;
use App\Models\AcademicYear;
use App\Models\AssessmentScore;
use App\Models\AttendanceRecord;
use App\Models\ExamPaper;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentAccount;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\SupplementarySpecialExam;
use App\Models\UnitRegistration;
use App\Models\User;
use App\Services\Providers\MpesaDarajaProvider;
use App\Support\Money;
use Illuminate\Pagination\LengthAwarePaginator;

class StudentPortalService
{
    public function __construct(protected AttendanceService $attendanceService) {}

    /**
     * Resolve the authenticated user's linked student profile (strictly self-scoped).
     */
    protected function resolveStudent(User $user): ?StudentProfile
    {
        return $user->studentProfile()
            ->with([
                'program:id,department_id,code,name,description,level,duration_months,is_active',
                'program.department:id,code,name,description,is_active',
                'intake:id,academic_year_id,name,start_date,end_date,is_active',
            ])
            ->first();
    }

    /**
     * Part 4 — My Program: Department, Enrolled Program, Active Class/Cohort, Academic Year & Semester.
     *
     * @return array<string, mixed>
     */
    public function getProgramProfile(User $user): array
    {
        $student = $this->resolveStudent($user);

        if (! $student) {
            return [
                'has_profile' => false,
                'student' => [
                    'admission_number' => $user->username,
                    'full_name' => $user->name ?: $user->username,
                    'status' => $user->is_active ? 'active' : 'inactive',
                    'admission_date' => $user->created_at?->format('Y-m-d'),
                ],
                'department' => null,
                'program' => null,
                'active_class' => null,
                'classes' => [],
                'active_enrollment' => null,
                'enrollment_history' => [],
                'intake' => null,
                'current_period' => [
                    'academic_year' => null,
                    'semester' => null,
                ],
            ];
        }

        $classes = $student->classes()
            ->with([
                'academicYear:id,code,name,start_date,end_date,is_current,is_active',
                'semester:id,academic_year_id,code,name,start_date,end_date,is_current,is_active',
                'intake:id,name',
            ])
            ->withCount('activeStudents')
            ->orderByDesc('class_student.created_at')
            ->get();

        $formattedClasses = $classes->map(fn ($cls) => [
            'id' => $cls->id,
            'code' => $cls->code,
            'name' => $cls->name,
            'description' => $cls->description,
            'capacity' => (int) $cls->capacity,
            'students_count' => (int) ($cls->active_students_count ?? 0),
            'is_active' => (bool) ($cls->is_active ?? true),
            'enrollment_status' => $cls->pivot?->status ?? 'active',
            'enrolled_at' => $cls->pivot?->created_at?->toIso8601String(),
            'academic_year' => $cls->academicYear ? [
                'id' => $cls->academicYear->id,
                'code' => $cls->academicYear->code,
                'name' => $cls->academicYear->name,
                'is_current' => (bool) $cls->academicYear->is_current,
            ] : null,
            'semester' => $cls->semester ? [
                'id' => $cls->semester->id,
                'code' => $cls->semester->code,
                'name' => $cls->semester->name,
                'is_current' => (bool) $cls->semester->is_current,
            ] : null,
            'intake' => $cls->intake ? [
                'id' => $cls->intake->id,
                'name' => $cls->intake->name,
            ] : null,
        ])->values()->all();

        $activeClass = collect($formattedClasses)->firstWhere('enrollment_status', 'active');

        $enrollmentModels = StudentEnrollment::with([
            'program:id,code,name',
            'classGroup:id,code,name',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->latest('id')
            ->get();

        $latestActiveEnrollment = $enrollmentModels->first(function (StudentEnrollment $e) {
            $status = $e->status instanceof \BackedEnum ? $e->status->value : (string) $e->status;

            return $status === 'active';
        });

        // Determine current academic period consistently from active class, active enrollment, latest registration, or institutional calendar
        $currentAy = $activeClass['academic_year'] ?? ($latestActiveEnrollment?->academicYear ? [
            'id' => $latestActiveEnrollment->academicYear->id,
            'code' => $latestActiveEnrollment->academicYear->code,
            'name' => $latestActiveEnrollment->academicYear->name,
            'is_current' => true,
        ] : null);

        $latestRegistration = null;
        if (! $currentAy || (! ($activeClass['semester'] ?? null) && ! $latestActiveEnrollment?->semester)) {
            $latestRegistration = UnitRegistration::with(['academicYear:id,code,name', 'semester:id,academic_year_id,code,name'])
                ->where('student_profile_id', $student->id)
                ->latest('id')
                ->first();
        }

        if (! $currentAy && $latestRegistration?->academicYear) {
            $currentAy = [
                'id' => $latestRegistration->academicYear->id,
                'code' => $latestRegistration->academicYear->code,
                'name' => $latestRegistration->academicYear->name,
                'is_current' => true,
            ];
        }

        if (! $currentAy) {
            $ayModel = AcademicYear::where(function ($q) {
                $q->where('is_current', true)->orWhere('is_active', true);
            })
                ->orderByDesc('is_current')
                ->orderByDesc('is_active')
                ->orderByDesc('start_date')
                ->first(['id', 'code', 'name', 'is_current']);
            if ($ayModel) {
                $currentAy = [
                    'id' => $ayModel->id,
                    'code' => $ayModel->code,
                    'name' => $ayModel->name,
                    'is_current' => (bool) $ayModel->is_current,
                ];
            }
        }

        $targetAyId = $currentAy['id'] ?? null;
        $currentSem = $activeClass['semester'] ?? null;

        if (! $currentSem && $latestActiveEnrollment?->semester && (! $targetAyId || (int) $latestActiveEnrollment->semester->academic_year_id === (int) $targetAyId)) {
            $currentSem = [
                'id' => $latestActiveEnrollment->semester->id,
                'code' => $latestActiveEnrollment->semester->code,
                'name' => $latestActiveEnrollment->semester->name,
                'is_current' => true,
            ];
        }

        if (! $currentSem && $latestRegistration?->semester && (! $targetAyId || (int) $latestRegistration->semester->academic_year_id === (int) $targetAyId)) {
            $currentSem = [
                'id' => $latestRegistration->semester->id,
                'code' => $latestRegistration->semester->code,
                'name' => $latestRegistration->semester->name,
                'is_current' => true,
            ];
        }

        if (! $currentSem) {
            $candidateSems = Semester::where(function ($q) {
                $q->where('is_current', true)->orWhere('is_active', true);
            })
                ->orderByDesc('is_current')
                ->orderByDesc('is_active')
                ->orderByDesc('start_date')
                ->get(['id', 'academic_year_id', 'code', 'name', 'is_current']);

            $semModel = $targetAyId
                ? ($candidateSems->firstWhere('academic_year_id', (int) $targetAyId) ?? $candidateSems->first())
                : $candidateSems->first();

            if ($semModel) {
                $currentSem = [
                    'id' => $semModel->id,
                    'code' => $semModel->code,
                    'name' => $semModel->name,
                    'is_current' => (bool) $semModel->is_current,
                ];
            }
        }

        $program = $student->program;
        $department = $program?->department;

        $enrollments = $enrollmentModels
            ->map(fn (StudentEnrollment $e) => [
                'id' => $e->id,
                'status' => $e->status instanceof \BackedEnum ? $e->status->value : (string) $e->status,
                'status_label' => $e->status instanceof EnrollmentStatus ? $e->status->label() : ucfirst((string) $e->status),
                'enrollment_date' => $e->enrollment_date?->format('Y-m-d'),
                'remarks' => $e->remarks,
                'program' => $e->program ? [
                    'id' => $e->program->id,
                    'code' => $e->program->code,
                    'name' => $e->program->name,
                ] : null,
                'class_group' => $e->classGroup ? [
                    'id' => $e->classGroup->id,
                    'code' => $e->classGroup->code,
                    'name' => $e->classGroup->name,
                ] : null,
                'academic_year' => $e->academicYear ? [
                    'id' => $e->academicYear->id,
                    'code' => $e->academicYear->code,
                    'name' => $e->academicYear->name,
                ] : null,
                'semester' => $e->semester ? [
                    'id' => $e->semester->id,
                    'code' => $e->semester->code,
                    'name' => $e->semester->name,
                ] : null,
            ])
            ->values()
            ->all();

        $activeEnrollment = collect($enrollments)->firstWhere('status', 'active') ?? ($enrollments[0] ?? null);

        return [
            'has_profile' => true,
            'student' => [
                'id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim($student->first_name.' '.$student->last_name),
                'status' => $student->status instanceof \BackedEnum ? $student->status->value : (string) $student->status,
                'admission_date' => $student->created_at?->format('Y-m-d'),
            ],
            'department' => $department ? [
                'id' => $department->id,
                'code' => $department->code,
                'name' => $department->name,
                'description' => $department->description,
                'is_active' => (bool) $department->is_active,
            ] : null,
            'program' => $program ? [
                'id' => $program->id,
                'code' => $program->code,
                'name' => $program->name,
                'description' => $program->description,
                'level' => $program->level,
                'duration_months' => (int) $program->duration_months,
                'is_active' => (bool) $program->is_active,
                'assigned_units_count' => $program->units()->count(),
            ] : null,
            'active_class' => $activeClass,
            'classes' => $formattedClasses,
            'active_enrollment' => $activeEnrollment,
            'enrollment_history' => $enrollments,
            'intake' => $student->intake ? [
                'id' => $student->intake->id,
                'name' => $student->intake->name,
                'start_date' => $student->intake->start_date?->format('Y-m-d'),
                'end_date' => $student->intake->end_date?->format('Y-m-d'),
            ] : null,
            'current_period' => [
                'academic_year' => $currentAy,
                'semester' => $currentSem,
            ],
        ];
    }

    /**
     * Part 5 — My Academic Units: ONLY units actually associated with the student's valid registrations.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAcademicUnits(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);

        if (! $student) {
            return [
                'has_profile' => false,
                'program' => null,
                'summary' => [
                    'total_registered_units' => 0,
                    'enrolled_units' => 0,
                    'pending_units' => 0,
                    'total_credits' => 0,
                    'latest_registration_status' => 'none',
                ],
                'units' => [],
                'filters' => [
                    'academic_years' => [],
                    'semesters' => [],
                ],
            ];
        }

        $allRegistrations = UnitRegistration::with([
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'items.unit:id,department_id,code,name,credit_hours,type,is_active',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByDesc('id')
            ->get();

        // Build distinct filter options strictly from this student's own academic records
        $academicYearOptions = [];
        $semesterOptions = [];
        foreach ($allRegistrations as $reg) {
            if ($reg->academicYear && ! isset($academicYearOptions[$reg->academicYear->id])) {
                $academicYearOptions[$reg->academicYear->id] = [
                    'id' => $reg->academicYear->id,
                    'code' => $reg->academicYear->code,
                    'name' => $reg->academicYear->name,
                ];
            }
            if ($reg->semester && ! isset($semesterOptions[$reg->semester->id])) {
                $semesterOptions[$reg->semester->id] = [
                    'id' => $reg->semester->id,
                    'academic_year_id' => $reg->semester->academic_year_id,
                    'code' => $reg->semester->code,
                    'name' => $reg->semester->name,
                ];
            }
        }

        $programSummary = $student->program ? [
            'id' => $student->program->id,
            'code' => $student->program->code,
            'name' => $student->program->name,
            'level' => $student->program->level,
        ] : null;

        $filterAyId = isset($filters['academic_year_id']) && $filters['academic_year_id'] !== '' ? (int) $filters['academic_year_id'] : null;
        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;
        $filterStatus = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        $search = isset($filters['search']) ? strtolower(trim((string) $filters['search'])) : '';

        $enrollmentsByAy = StudentEnrollment::with('program:id,code,name,level')
            ->where('student_profile_id', $student->id)
            ->orderByDesc('id')
            ->get()
            ->groupBy('academic_year_id');

        $allUnitsFlattened = [];
        $filteredUnits = [];

        foreach ($allRegistrations as $reg) {
            $periodEnrollment = $enrollmentsByAy->get($reg->academic_year_id)?->firstWhere('status', 'active')
                ?? $enrollmentsByAy->get($reg->academic_year_id)?->first();

            $rowProgram = $periodEnrollment?->program ? [
                'id' => $periodEnrollment->program->id,
                'code' => $periodEnrollment->program->code,
                'name' => $periodEnrollment->program->name,
                'level' => $periodEnrollment->program->level,
            ] : $programSummary;

            foreach ($reg->items as $item) {
                if (strtolower((string) $item->status) === 'dropped') {
                    continue;
                }
                $unit = $item->unit;
                if (! $unit) {
                    continue;
                }

                $entry = [
                    'id' => $item->id,
                    'registration_id' => $reg->id,
                    'unit_id' => $unit->id,
                    'unit_code' => $unit->code,
                    'unit_name' => $unit->name,
                    'credit_hours' => (int) $unit->credit_hours,
                    'unit_type' => $unit->type ?? 'Core',
                    'program' => $rowProgram,
                    'academic_year' => $reg->academicYear ? [
                        'id' => $reg->academicYear->id,
                        'code' => $reg->academicYear->code,
                        'name' => $reg->academicYear->name,
                    ] : null,
                    'semester' => $reg->semester ? [
                        'id' => $reg->semester->id,
                        'code' => $reg->semester->code,
                        'name' => $reg->semester->name,
                    ] : null,
                    'registration_status' => (string) $reg->status,
                    'item_status' => (string) $item->status,
                    'submitted_at' => $reg->submitted_at?->toIso8601String(),
                    'approved_at' => $reg->approved_at?->toIso8601String(),
                    'remarks' => $reg->remarks,
                ];

                $allUnitsFlattened[] = $entry;

                if ($filterAyId !== null && (int) $reg->academic_year_id !== $filterAyId) {
                    continue;
                }
                if ($filterSemId !== null && (int) $reg->semester_id !== $filterSemId) {
                    continue;
                }
                if ($filterStatus !== '' && $filterStatus !== 'all' && strtolower((string) $reg->status) !== $filterStatus) {
                    continue;
                }
                if ($search !== '') {
                    $haystack = strtolower($unit->code.' '.$unit->name);
                    if (! str_contains($haystack, $search)) {
                        continue;
                    }
                }

                $filteredUnits[] = $entry;
            }
        }

        $enrolledUnits = collect($allUnitsFlattened)->filter(
            fn ($u) => $u['registration_status'] === 'approved' && $u['item_status'] === 'enrolled'
        );
        $pendingUnits = collect($allUnitsFlattened)->filter(
            fn ($u) => in_array($u['registration_status'], ['draft', 'submitted'], true)
        );

        return [
            'has_profile' => true,
            'program' => $programSummary,
            'summary' => [
                'total_registered_units' => count($allUnitsFlattened),
                'enrolled_units' => $enrolledUnits->count(),
                'pending_units' => $pendingUnits->count(),
                'total_credits' => (int) $enrolledUnits->sum('credit_hours'),
                'latest_registration_status' => $allRegistrations->first()?->status ?? 'none',
            ],
            'units' => array_values($filteredUnits),
            'filters' => [
                'academic_years' => array_values($academicYearOptions),
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Part 6 — Academic Records: Strictly published exam/final results, published semester summaries & published coursework.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAcademicRecords(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);

        if (! $student) {
            return [
                'has_profile' => false,
                'summary' => [
                    'cumulative_gpa' => null,
                    'latest_semester_gpa' => null,
                    'credits_earned' => 0.0,
                    'credits_attempted' => 0.0,
                    'academic_standing' => null,
                    'published_results_count' => 0,
                    'passed_units_count' => 0,
                    'coursework_count' => 0,
                    'semesters_completed' => 0,
                ],
                'semester_summaries' => [],
                'results' => [],
                'coursework' => [],
                'filters' => [
                    'semesters' => [],
                ],
            ];
        }

        $filterSemId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;

        // Load student's results in one query and immediately isolate published rows ONLY (unpublished strictly excluded)
        $allStudentResults = StudentUnitResult::with([
            'unit:id,code,name,credit_hours,type',
            'semester:id,academic_year_id,code,name',
            'semester.academicYear:id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByDesc('semester_id')
            ->orderBy('id')
            ->get();

        $allPublishedResults = $allStudentResults->where('is_published', true)->values();
        $unpublishedSemesterIds = $allStudentResults->where('is_published', false)
            ->pluck('semester_id')
            ->unique()
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $publishedSemesterIds = $allPublishedResults->pluck('semester_id')->unique()->values()->all();

        // Semester summaries filtered strictly to semesters with published results (zero unpublished GPA leak)
        $summaries = empty($publishedSemesterIds)
            ? collect()
            : StudentSemesterSummary::with([
                'semester:id,academic_year_id,code,name',
                'semester.academicYear:id,code,name',
            ])
                ->where('student_profile_id', $student->id)
                ->whereIn('semester_id', $publishedSemesterIds)
                ->orderByDesc('semester_id')
                ->get();

        $summaries = app(ResultConsolidationService::class)->maskSummariesForPublishedScope(
            $student->id,
            $allPublishedResults,
            $summaries,
            $unpublishedSemesterIds
        );
        $latestSummary = $summaries->first();

        // Published/locked coursework assessments ONLY (draft assessments & dropped units strictly excluded in SQL)
        $allCoursework = AssessmentScore::with([
            'assessment.assessmentType:id,name',
            'assessment.teacherAssignment.unit:id,code,name',
            'assessment.teacherAssignment.semester:id,academic_year_id,code,name',
            'assessment.teacherAssignment.semester.academicYear:id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->whereHas('assessment', function ($aq) use ($student) {
                $aq->whereIn('status', ['published', 'locked'])
                    ->whereHas('teacherAssignment', function ($taq) use ($student) {
                        $taq->where(function ($dropFilter) use ($student) {
                            $dropFilter->whereNotExists(function ($sq) use ($student) {
                                $sq->selectRaw('1')
                                    ->from('unit_registration_items as uri')
                                    ->join('unit_registrations as ur', 'ur.id', '=', 'uri.unit_registration_id')
                                    ->whereColumn('uri.unit_id', 'teacher_assignments.unit_id')
                                    ->whereColumn('ur.semester_id', 'teacher_assignments.semester_id')
                                    ->where('ur.student_profile_id', $student->id)
                                    ->where('uri.status', 'dropped');
                            })->orWhereExists(function ($nq) use ($student) {
                                $nq->selectRaw('1')
                                    ->from('unit_registration_items as uri2')
                                    ->join('unit_registrations as ur2', 'ur2.id', '=', 'uri2.unit_registration_id')
                                    ->whereColumn('uri2.unit_id', 'teacher_assignments.unit_id')
                                    ->whereColumn('ur2.semester_id', 'teacher_assignments.semester_id')
                                    ->where('ur2.student_profile_id', $student->id)
                                    ->where('ur2.status', '!=', 'rejected')
                                    ->where('uri2.status', '!=', 'dropped');
                            });
                        });
                    });
            })
            ->orderByDesc('updated_at')
            ->get()
            ->values();

        // Build distinct semester filter options strictly from published results/coursework
        $semesterOptions = [];
        foreach ($allPublishedResults as $res) {
            if ($res->semester && ! isset($semesterOptions[$res->semester->id])) {
                $semesterOptions[$res->semester->id] = [
                    'id' => $res->semester->id,
                    'code' => $res->semester->code,
                    'name' => $res->semester->name,
                    'academic_year_name' => $res->semester->academicYear?->name,
                ];
            }
        }
        foreach ($allCoursework as $cw) {
            $sem = $cw->assessment?->teacherAssignment?->semester;
            if ($sem && ! isset($semesterOptions[$sem->id])) {
                $semesterOptions[$sem->id] = [
                    'id' => $sem->id,
                    'code' => $sem->code,
                    'name' => $sem->name,
                    'academic_year_name' => $sem->academicYear?->name,
                ];
            }
        }

        $filteredResults = $allPublishedResults
            ->when($filterSemId !== null, fn ($c) => $c->where('semester_id', $filterSemId))
            ->map(fn (StudentUnitResult $r) => [
                'id' => $r->id,
                'unit_id' => $r->unit_id,
                'unit_code' => $r->unit?->code ?? 'N/A',
                'unit_name' => $r->unit?->name ?? 'N/A',
                'semester_id' => $r->semester_id,
                'semester_name' => $r->semester?->name ?? 'N/A',
                'academic_year_name' => $r->semester?->academicYear?->name ?? 'N/A',
                'coursework_score' => round((float) $r->coursework_score, 2),
                'exam_score' => round((float) $r->exam_score, 2),
                'total_score' => round((float) $r->total_score, 2),
                'grade' => $r->grade,
                'grade_point' => round((float) $r->grade_point, 2),
                'credit_hours' => round((float) $r->credit_hours, 1),
                'credit_points' => round((float) $r->credit_points, 2),
                'result_status' => $r->result_status,
                'approved_at' => $r->approved_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        $filteredCoursework = $allCoursework
            ->when($filterSemId !== null, fn ($c) => $c->filter(
                fn (AssessmentScore $sc) => (int) ($sc->assessment?->teacherAssignment?->semester_id ?? 0) === $filterSemId
            ))
            ->map(function (AssessmentScore $sc) {
                $maxScore = (float) ($sc->assessment?->max_score ?? 100);
                $score = (float) $sc->score;
                $percentage = $maxScore > 0 ? round(($score / $maxScore) * 100, 1) : 0.0;

                return [
                    'id' => $sc->id,
                    'title' => $sc->assessment?->title ?? 'Coursework Assessment',
                    'assessment_type' => $sc->assessment?->assessmentType?->name ?? 'Coursework',
                    'status' => $sc->assessment?->status ?? 'published',
                    'unit_code' => $sc->assessment?->teacherAssignment?->unit?->code ?? 'N/A',
                    'unit_name' => $sc->assessment?->teacherAssignment?->unit?->name ?? 'N/A',
                    'semester_id' => $sc->assessment?->teacherAssignment?->semester_id,
                    'semester_name' => $sc->assessment?->teacherAssignment?->semester?->name ?? 'N/A',
                    'academic_year_name' => $sc->assessment?->teacherAssignment?->semester?->academicYear?->name ?? 'N/A',
                    'score' => round($score, 2),
                    'max_score' => round($maxScore, 2),
                    'percentage' => $percentage,
                    'due_date' => $sc->assessment?->due_date?->format('Y-m-d'),
                    'remarks' => $sc->remarks,
                ];
            })
            ->values()
            ->all();

        $formattedSummaries = $summaries->map(fn (StudentSemesterSummary $s) => [
            'id' => $s->id,
            'semester_id' => $s->semester_id,
            'semester_name' => $s->semester?->name ?? 'N/A',
            'academic_year_name' => $s->semester?->academicYear?->name ?? 'N/A',
            'credits_attempted' => round((float) $s->credits_attempted, 1),
            'credits_earned' => round((float) $s->credits_earned, 1),
            'semester_gpa' => round((float) $s->semester_gpa, 2),
            'cumulative_credits_attempted' => round((float) $s->cumulative_credits_attempted, 1),
            'cumulative_credits_earned' => round((float) $s->cumulative_credits_earned, 1),
            'cumulative_gpa' => round((float) $s->cumulative_gpa, 2),
            'academic_standing' => $s->academic_standing,
            'is_frozen_transcript' => (bool) $s->is_frozen_transcript,
        ])->values()->all();

        $isPassedResult = function (StudentUnitResult $r): bool {
            $st = strtolower((string) $r->result_status);
            $gr = strtoupper(trim((string) $r->grade));

            if (in_array($st, ['fail', 'failed', 'incomplete', 'absent', 'draft'], true)) {
                return false;
            }
            if (in_array($gr, ['F', 'E', 'INC', 'ABS', 'FAIL'], true)) {
                return false;
            }

            return in_array($st, ['pass', 'passed'], true) || (float) $r->grade_point > 0;
        };

        $passedCount = $allPublishedResults->filter($isPassedResult)->count();
        $earnedCreditsFallback = (float) $allPublishedResults->filter($isPassedResult)->sum('credit_hours');

        return [
            'has_profile' => true,
            'summary' => [
                'cumulative_gpa' => $latestSummary ? round((float) $latestSummary->cumulative_gpa, 2) : null,
                'latest_semester_gpa' => $latestSummary ? round((float) $latestSummary->semester_gpa, 2) : null,
                'credits_earned' => $latestSummary
                    ? round((float) $latestSummary->cumulative_credits_earned, 1)
                    : round($earnedCreditsFallback, 1),
                'credits_attempted' => $latestSummary
                    ? round((float) $latestSummary->cumulative_credits_attempted, 1)
                    : round((float) $allPublishedResults->sum('credit_hours'), 1),
                'academic_standing' => $latestSummary?->academic_standing,
                'published_results_count' => $allPublishedResults->count(),
                'passed_units_count' => $passedCount,
                'coursework_count' => $allCoursework->count(),
                'semesters_completed' => count($publishedSemesterIds),
            ],
            'semester_summaries' => $formattedSummaries,
            'results' => $filteredResults,
            'coursework' => $filteredCoursework,
            'filters' => [
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Part 7 — Student Financial Information: Strictly read-only self-scoped account, invoices & payments.
     *
     * @return array<string, mixed>
     */
    public function getFeesOverview(User $user): array
    {
        $student = $this->resolveStudent($user);

        if (! $student) {
            $currency = Setting::get('currency') ?: 'KES';

            return [
                'has_profile' => false,
                'currency' => $currency,
                'account_number' => null,
                'account_status' => null,
                'summary' => [
                    'total_billed' => 0.0,
                    'total_paid' => 0.0,
                    'total_allocated' => 0.0,
                    'unallocated_credit' => 0.0,
                    'invoice_outstanding_balance' => 0.0,
                    'outstanding_balance' => 0.0,
                    'credit_balance' => 0.0,
                    'payment_progress_percent' => 0.0,
                    'invoices_count' => 0,
                    'unpaid_invoices_count' => 0,
                    'payments_count' => 0,
                ],
                'invoices' => [],
                'payments' => [],
                'unallocated_payments' => [],
                'recent_ledger_entries' => [],
            ];
        }

        $account = StudentAccount::where('student_profile_id', $student->id)->first();
        $currency = $account?->currency ?: (Setting::get('currency') ?: 'KES');

        $allInvoices = Invoice::with([
            'feeStructure:id,name,type',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'semester.academicYear:id,code,name',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        $allPayments = Payment::where('student_profile_id', $student->id)
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get();

        if ($allPayments->isNotEmpty()) {
            $allPayments->loadMissing([
                'invoice:id,invoice_number,description,status,amount',
                'allocations' => fn ($q) => $q->with('invoice:id,invoice_number,description,status,amount')->orderBy('id'),
            ]);
        }

        $ledgerService = app(StudentLedgerService::class);
        $ledgerPreview = $ledgerService->getStudentLedger(
            $student->id,
            ['sort_direction' => 'desc', 'per_page' => 15],
            isStaffViewer: false,
            context: [
                'student' => $student,
                'account' => $account,
                'invoices' => $allInvoices,
                'payments' => $allPayments,
                'skip_account_provision' => true,
                'default_currency' => $currency,
            ]
        );
        $balances = $ledgerPreview['balance_summary'];
        $currency = $balances['currency'] ?: $currency;

        $invoices = $allInvoices->filter(fn (Invoice $inv) => ! in_array($inv->status, ['draft', 'cancelled'], true))->values();
        $payments = $allPayments->filter(fn (Payment $p) => $p->status === PaymentStatus::COMPLETED->value)->values();

        $totalBilled = $balances['total_billed'];
        $totalPaid = $balances['total_paid'];
        $outstandingBalance = $balances['balance'];
        $progressPercent = $balances['payment_progress_percent'];

        $methodLabels = [
            'm-pesa' => 'M-Pesa',
            'bank' => 'Bank Transfer',
            'cash' => 'Cash',
            'card' => 'Card',
            'waiver' => 'Waiver / Bursary',
        ];

        $formattedInvoices = $invoices->map(function (Invoice $inv) {
            $amountStr = Money::fromDecimalString($inv->amount ?? '0.00');
            $paidStr = Money::fromDecimalString($inv->amount_paid ?? '0.00');
            $balanceStr = $inv->status === 'cancelled'
                ? '0.00'
                : Money::maxZero(Money::sub($amountStr, $paidStr));

            return [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 5, '0', STR_PAD_LEFT),
                'description' => $inv->description,
                'fee_type' => $inv->feeStructure?->type instanceof FeeType ? $inv->feeStructure->type->value : ($inv->feeStructure?->type ?? 'general'),
                'fee_structure_name' => $inv->feeStructure?->name,
                'academic_year_name' => $inv->academic_year_name_snapshot ?: ($inv->academicYear?->name ?? $inv->semester?->academicYear?->name),
                'semester_name' => $inv->semester_name_snapshot ?: $inv->semester?->name,
                'issue_date' => $inv->issue_date?->format('Y-m-d'),
                'amount' => Money::toFloat($amountStr),
                'amount_paid' => Money::toFloat($paidStr),
                'balance' => Money::toFloat($balanceStr),
                'due_date' => $inv->due_date?->format('Y-m-d'),
                'status' => $inv->status,
                'status_label' => InvoiceStatus::normalize((string) $inv->status)->label(),
                'is_overdue' => $inv->isCurrentlyOverdue(),
                'created_at' => $inv->created_at?->toIso8601String(),
            ];
        })->values()->all();

        $formattedPayments = $payments->map(fn (Payment $p) => [
            'id' => $p->id,
            'receipt_number' => $p->receipt_number ?: 'RCP-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT),
            'reference_number' => $p->reference_number,
            'invoice_id' => $p->invoice_id,
            'invoice_description' => $p->invoice?->description,
            'amount' => Money::toFloat($p->amount ?? '0.00'),
            'allocated_amount' => Money::toFloat($p->allocated_amount ?? '0.00'),
            'unallocated_amount' => Money::toFloat($p->unallocated_amount ?? '0.00'),
            'allocations_count' => $p->relationLoaded('allocations') ? $p->allocations->count() : (int) ($p->allocations_count ?? 0),
            'payment_method' => $p->payment_method,
            'payment_method_label' => $p->methodLabel(),
            'payment_date' => $p->payment_date?->toIso8601String(),
            'status' => $p->status,
            'remarks' => $p->remarks,
        ])->values()->all();

        return [
            'has_profile' => true,
            'currency' => $currency,
            'account_number' => $balances['account_number'],
            'account_status' => $balances['account_status'],
            'summary' => [
                'total_billed' => round($totalBilled, 2),
                'total_paid' => round($totalPaid, 2),
                'total_allocated' => $balances['total_allocated'],
                'unallocated_credit' => $balances['unallocated_credit'],
                'invoice_outstanding_balance' => $balances['invoice_outstanding_balance'],
                'outstanding_balance' => round($outstandingBalance, 2),
                'credit_balance' => $balances['credit_balance'],
                'payment_progress_percent' => $progressPercent,
                'invoices_count' => $invoices->count(),
                'unpaid_invoices_count' => $invoices->whereIn('status', InvoiceStatus::openDbValues())->count(),
                'payments_count' => $payments->where('status', 'completed')->count(),
            ],
            'invoices' => $formattedInvoices,
            'payments' => $formattedPayments,
            'unallocated_payments' => $ledgerPreview['unallocated_payments'] ?? [],
            'recent_ledger_entries' => $ledgerPreview['entries'] ?? [],
            'mpesa_status' => app(MpesaDarajaProvider::class)->safeStatus(),
        ];
    }

    /**
     * Part 8 — Student Attendance: Strictly read-only self-scoped summary, per-unit stats & session history.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getAttendanceOverview(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        $minThreshold = AttendanceService::getMinAttendanceThreshold();

        if (! $student) {
            return [
                'has_profile' => false,
                'summary' => [
                    'total_sessions' => 0,
                    'present' => 0,
                    'late' => 0,
                    'excused' => 0,
                    'absent' => 0,
                    'attendance_rate' => 0.0,
                    'min_attendance_percentage' => $minThreshold,
                    'standing' => 'no_sessions',
                    'below_threshold_units_count' => 0,
                ],
                'by_unit' => [],
                'records' => [],
                'filters' => [
                    'units' => [],
                    'semesters' => [],
                ],
            ];
        }

        $allRecords = AttendanceRecord::with([
            'session.teacherAssignment.unit:id,code,name',
            'session.teacherAssignment.classGroup:id,code,name',
            'session.teacherAssignment.semester:id,code,name,academic_year_id',
        ])
            ->where('student_profile_id', $student->id)
            ->orderByDesc('id')
            ->get();

        $filterSemesterId = isset($filters['semester_id']) && $filters['semester_id'] !== '' ? (int) $filters['semester_id'] : null;
        $filterUnitId = isset($filters['unit_id']) && $filters['unit_id'] !== '' ? (int) $filters['unit_id'] : null;
        $filterStatus = isset($filters['status']) ? strtolower(trim((string) $filters['status'])) : '';
        $filterDateFrom = isset($filters['date_from']) && trim((string) $filters['date_from']) !== '' ? trim((string) $filters['date_from']) : null;
        $filterDateTo = isset($filters['date_to']) && trim((string) $filters['date_to']) !== '' ? trim((string) $filters['date_to']) : null;

        $unitOptions = [];
        $semesterOptions = [];
        foreach ($allRecords as $rec) {
            $unit = $rec->session?->teacherAssignment?->unit;
            if ($unit && ! isset($unitOptions[$unit->id])) {
                $unitOptions[$unit->id] = [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                ];
            }
            $sem = $rec->session?->teacherAssignment?->semester;
            if ($sem && ! isset($semesterOptions[$sem->id])) {
                $semesterOptions[$sem->id] = [
                    'id' => $sem->id,
                    'code' => $sem->code,
                    'name' => $sem->name,
                ];
            }
        }

        // Scope summary & per-unit aggregation by semester if selected
        $scopedRecords = $filterSemesterId !== null
            ? $allRecords->filter(fn (AttendanceRecord $r) => (int) ($r->session?->teacherAssignment?->semester_id ?? 0) === $filterSemesterId)
            : $allRecords;

        $present = 0;
        $late = 0;
        $excused = 0;
        $absent = 0;
        $unitBuckets = [];

        foreach ($scopedRecords as $rec) {
            $status = strtolower((string) $rec->status);
            if ($status === 'present') {
                $present++;
            } elseif ($status === 'late') {
                $late++;
            } elseif ($status === 'excused') {
                $excused++;
            } else {
                $absent++;
            }

            $ta = $rec->session?->teacherAssignment;
            $unit = $ta?->unit;
            if ($unit) {
                $bucketKey = $filterSemesterId === null && $ta?->semester_id
                    ? $unit->id.':'.$ta->semester_id
                    : (string) $unit->id;

                if (! isset($unitBuckets[$bucketKey])) {
                    $unitBuckets[$bucketKey] = [
                        'unit_id' => $unit->id,
                        'unit_code' => $unit->code ?? 'N/A',
                        'unit_name' => $unit->name ?? 'N/A',
                        'semester_id' => $ta?->semester_id,
                        'semester_name' => $ta?->semester?->name,
                        'total' => 0,
                        'present' => 0,
                        'late' => 0,
                        'excused' => 0,
                        'absent' => 0,
                    ];
                }
                $unitBuckets[$bucketKey]['total']++;
                if (in_array($status, ['present', 'late', 'excused'], true)) {
                    $unitBuckets[$bucketKey][$status]++;
                } else {
                    $unitBuckets[$bucketKey]['absent']++;
                }
            }
        }

        $totalSessions = $present + $late + $excused + $absent;
        $denominator = $present + $late + $absent;
        $attendanceRate = $denominator > 0
            ? round((($present + $late) / $denominator) * 100, 1)
            : ($totalSessions > 0 ? 100.0 : 0.0);

        $unitStats = collect($unitBuckets)->map(function (array $st) use ($minThreshold) {
            $uDenom = $st['present'] + $st['late'] + $st['absent'];
            $st['percentage'] = $uDenom > 0
                ? round((($st['present'] + $st['late']) / $uDenom) * 100, 1)
                : ($st['total'] > 0 ? 100.0 : 0.0);
            $st['min_attendance_percentage'] = $minThreshold;
            $st['standing'] = AttendanceService::classifyAttendanceStanding($st['percentage'], $st['total'], $minThreshold);

            return $st;
        })->values()->all();

        $belowThresholdUnitsCount = collect($unitStats)->where('standing', 'ineligible')->count();

        $formattedRecords = $scopedRecords
            ->filter(function (AttendanceRecord $rec) use ($filterUnitId, $filterStatus, $filterDateFrom, $filterDateTo) {
                if ($filterUnitId !== null && (int) ($rec->session?->teacherAssignment?->unit_id ?? 0) !== $filterUnitId) {
                    return false;
                }
                if ($filterStatus !== '' && $filterStatus !== 'all' && strtolower((string) $rec->status) !== $filterStatus) {
                    return false;
                }
                $d = $rec->session?->session_date?->format('Y-m-d');
                if ($filterDateFrom !== null && $d !== null && $d < $filterDateFrom) {
                    return false;
                }
                if ($filterDateTo !== null && $d !== null && $d > $filterDateTo) {
                    return false;
                }

                return true;
            })
            ->sortByDesc(fn (AttendanceRecord $rec) => ($rec->session?->session_date?->format('Y-m-d') ?? '0000-00-00').' '.($rec->session?->start_time ?? '00:00:00'))
            ->map(fn (AttendanceRecord $rec) => [
                'id' => $rec->id,
                'session_id' => $rec->attendance_session_id,
                'session_date' => $rec->session?->session_date?->format('Y-m-d'),
                'start_time' => $rec->session?->start_time ? substr((string) $rec->session->start_time, 0, 5) : null,
                'end_time' => $rec->session?->end_time ? substr((string) $rec->session->end_time, 0, 5) : null,
                'topic' => $rec->session?->topic,
                'unit_id' => $rec->session?->teacherAssignment?->unit_id,
                'unit_code' => $rec->session?->teacherAssignment?->unit?->code ?? 'N/A',
                'unit_name' => $rec->session?->teacherAssignment?->unit?->name ?? 'N/A',
                'semester_id' => $rec->session?->teacherAssignment?->semester_id,
                'semester_name' => $rec->session?->teacherAssignment?->semester?->name,
                'class_code' => $rec->session?->teacherAssignment?->classGroup?->code,
                'class_name' => $rec->session?->teacherAssignment?->classGroup?->name,
                'status' => strtolower((string) $rec->status),
                'remarks' => $rec->remarks,
            ])
            ->values()
            ->all();

        return [
            'has_profile' => true,
            'summary' => [
                'total_sessions' => $totalSessions,
                'present' => $present,
                'late' => $late,
                'excused' => $excused,
                'absent' => $absent,
                'attendance_rate' => $attendanceRate,
                'min_attendance_percentage' => $minThreshold,
                'standing' => AttendanceService::classifyAttendanceStanding($attendanceRate, $totalSessions, $minThreshold),
                'below_threshold_units_count' => $belowThresholdUnitsCount,
            ],
            'by_unit' => $unitStats,
            'records' => $formattedRecords,
            'filters' => [
                'units' => array_values($unitOptions),
                'semesters' => array_values($semesterOptions),
            ],
        ];
    }

    /**
     * Paginated list of own non-draft invoices for the Student Portal.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMyInvoices(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        $currency = Setting::get('currency') ?: 'KES';

        if (! $student) {
            return [
                'has_profile' => false,
                'currency' => $currency,
                'summary' => [
                    'total_billed' => 0.0,
                    'total_paid' => 0.0,
                    'outstanding_balance' => 0.0,
                    'open_count' => 0,
                ],
                'invoices' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 15,
                    'total' => 0,
                ],
            ];
        }

        $query = Invoice::query()
            ->with([
                'academicYear:id,code,name',
                'semester:id,academic_year_id,code,name',
                'program:id,code,name',
                'feeStructure:id,code,name,type',
            ])
            ->withCount('items')
            ->where('student_profile_id', $student->id)
            ->where('status', '!=', InvoiceStatus::DRAFT->value)
            ->orderByDesc('id');

        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->statusFilter((string) $filters['status']);
        }

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('invoice_number', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            });
        }

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate($perPage);

        $account = StudentAccount::where('student_profile_id', $student->id)->first();
        $balances = app(StudentLedgerService::class)->calculateStudentBalances($student->id, $account);

        $formatted = $paginator->getCollection()->map(function (Invoice $inv) use ($currency) {
            $amt = Money::fromDecimalString($inv->amount ?? '0.00');
            $paid = Money::fromDecimalString($inv->amount_paid ?? '0.00');
            $rem = $inv->status === InvoiceStatus::CANCELLED->value
                ? '0.00'
                : Money::maxZero(Money::sub($amt, $paid));

            return [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number ?: 'INV-'.str_pad((string) $inv->id, 6, '0', STR_PAD_LEFT),
                'description' => $inv->description,
                'issue_date' => $inv->issue_date?->format('Y-m-d') ?? $inv->created_at?->format('Y-m-d'),
                'due_date' => $inv->due_date?->format('Y-m-d'),
                'program_name' => $inv->program_name_snapshot ?: ($inv->program ? "{$inv->program->code} — {$inv->program->name}" : null),
                'academic_year_name' => $inv->academic_year_name_snapshot ?: ($inv->academicYear?->name ?? $inv->semester?->academicYear?->name),
                'semester_name' => $inv->semester_name_snapshot ?: $inv->semester?->name,
                'items_count' => (int) ($inv->items_count ?? 0),
                'subtotal' => Money::toFloat($inv->subtotal ?: $amt),
                'discount_amount' => Money::toFloat($inv->discount_amount ?? '0.00'),
                'amount' => Money::toFloat($amt),
                'amount_paid' => Money::toFloat($paid),
                'balance' => Money::toFloat($rem),
                'currency' => $inv->currency ?: $currency,
                'status' => $inv->canonicalStatus()->value,
                'status_label' => $inv->canonicalStatus()->label(),
                'is_overdue' => $inv->isCurrentlyOverdue(),
            ];
        })->values()->all();

        $academicYears = AcademicYear::query()->orderByDesc('is_current')->orderByDesc('start_date')->get(['id', 'code', 'name']);

        return [
            'has_profile' => true,
            'currency' => $account?->currency ?: $currency,
            'account_number' => $account?->account_number,
            'summary' => [
                'total_billed' => $balances['total_billed'],
                'total_paid' => $balances['total_paid'],
                'outstanding_balance' => $balances['balance'],
                'credit_balance' => $balances['credit_balance'],
                'unallocated_credit' => $balances['unallocated_credit'],
                'invoice_outstanding_balance' => $balances['invoice_outstanding_balance'],
                'open_count' => $balances['open_invoices_count'],
            ],
            'invoices' => $formatted,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'filters' => [
                'academic_years' => $academicYears,
            ],
        ];
    }

    /**
     * Authoritative self-scoped Student Portal invoice detail with immutable line items & payments.
     *
     * @return array<string, mixed>
     */
    public function getMyInvoiceDetail(User $user, Invoice $invoice): array
    {
        $student = $this->resolveStudent($user);
        if (! $student || (int) $invoice->student_profile_id !== (int) $student->id || $invoice->status === InvoiceStatus::DRAFT->value) {
            abort(403, 'Unauthorized access to invoice details.');
        }

        $invoice->load([
            'studentAccount:id,student_profile_id,account_number,currency,status',
            'program:id,code,name',
            'academicYear:id,code,name',
            'semester:id,academic_year_id,code,name',
            'items' => fn ($q) => $q->orderBy('id'),
            'allocations' => fn ($q) => $q->with('payment:id,receipt_number,reference_number,payment_method,payment_date,status')->orderBy('id'),
            'payments' => fn ($q) => $q->where('status', PaymentStatus::COMPLETED->value)->orderByDesc('payment_date')->orderByDesc('id'),
        ]);

        $amt = Money::fromDecimalString($invoice->amount ?? '0.00');
        $paid = Money::fromDecimalString($invoice->amount_paid ?? '0.00');
        $rem = $invoice->status === InvoiceStatus::CANCELLED->value ? '0.00' : Money::maxZero(Money::sub($amt, $paid));
        $currency = $invoice->currency ?: (Setting::get('currency') ?: 'KES');

        $instituteName = Setting::get('institution_name') ?: 'Emining Training Institute';
        $instituteEmail = Setting::get('institution_email');
        $institutePhone = Setting::get('institution_phone');

        return [
            'institute' => [
                'name' => $instituteName,
                'email' => $instituteEmail,
                'phone' => $institutePhone,
            ],
            'invoice' => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number ?: 'INV-'.str_pad((string) $invoice->id, 6, '0', STR_PAD_LEFT),
                'description' => $invoice->description,
                'issue_date' => $invoice->issue_date?->format('Y-m-d') ?? $invoice->created_at?->format('Y-m-d'),
                'due_date' => $invoice->due_date?->format('Y-m-d'),
                'currency' => $currency,
                'subtotal' => Money::toFloat($invoice->subtotal ?: $amt),
                'discount_amount' => Money::toFloat($invoice->discount_amount ?? '0.00'),
                'amount' => Money::toFloat($amt),
                'amount_paid' => Money::toFloat($paid),
                'balance' => Money::toFloat($rem),
                'status' => $invoice->canonicalStatus()->value,
                'status_label' => $invoice->canonicalStatus()->label(),
                'is_overdue' => $invoice->isCurrentlyOverdue(),
                'notes' => $invoice->notes,
                'cancellation_reason' => $invoice->status === InvoiceStatus::CANCELLED->value ? $invoice->cancellation_reason : null,
                'cancelled_at' => $invoice->cancelled_at?->toIso8601String(),
                'student_name' => $invoice->student_name_snapshot ?: trim($student->first_name.' '.$student->last_name),
                'admission_number' => $invoice->admission_number_snapshot ?: $student->admission_number,
                'account_number' => $invoice->studentAccount?->account_number,
                'program_name' => $invoice->program_name_snapshot ?: ($invoice->program ? "{$invoice->program->code} — {$invoice->program->name}" : null),
                'academic_year_name' => $invoice->academic_year_name_snapshot ?: $invoice->academicYear?->name,
                'semester_name' => $invoice->semester_name_snapshot ?: $invoice->semester?->name,
                'items' => $invoice->items->map(fn ($item) => [
                    'id' => $item->id,
                    'fee_code' => $item->fee_code_snapshot,
                    'description' => $item->description,
                    'category' => $item->category,
                    'category_label' => FeeType::tryFrom((string) $item->category)?->label() ?? ucfirst((string) $item->category),
                    'quantity' => (int) $item->quantity,
                    'unit_amount' => Money::toFloat($item->unit_amount),
                    'total_amount' => Money::toFloat($item->total_amount),
                ])->values()->all(),
                'payments' => $this->mergeInvoicePaymentsForStudent($invoice),
            ],
        ];
    }

    /**
     * Authoritative self-scoped Student Portal confirmed payments & receipt listing.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMyPayments(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        $currency = Setting::get('currency') ?: 'KES';

        if (! $student) {
            return [
                'has_profile' => false,
                'currency' => $currency,
                'summary' => [
                    'total_paid' => 0.0,
                    'total_allocated' => 0.0,
                    'unallocated_amount' => 0.0,
                    'payments_count' => 0,
                ],
                'payments' => [],
                'meta' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => 15,
                    'total' => 0,
                ],
            ];
        }

        $query = Payment::query()
            ->with([
                'invoice:id,invoice_number,description',
                'allocations.invoice:id,invoice_number,description,amount,amount_paid,balance,status',
            ])
            ->withCount('allocations')
            ->where('student_profile_id', $student->id)
            ->where('status', PaymentStatus::COMPLETED->value)
            ->orderByDesc('payment_date')
            ->orderByDesc('id');

        if (! empty($filters['payment_method']) && $filters['payment_method'] !== 'all') {
            $query->where('payment_method', (string) $filters['payment_method']);
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('receipt_number', 'like', "%{$term}%")
                    ->orWhere('reference_number', 'like', "%{$term}%")
                    ->orWhere('external_reference', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            });
        }

        $perPage = max(1, min(50, (int) ($filters['per_page'] ?? 15)));
        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->paginate($perPage);

        $allConfirmed = Payment::query()
            ->where('student_profile_id', $student->id)
            ->where('status', PaymentStatus::COMPLETED->value)
            ->get(['id', 'amount', 'allocated_amount', 'unallocated_amount']);

        $totalPaid = '0.00';
        $totalAllocated = '0.00';
        $totalUnallocated = '0.00';
        foreach ($allConfirmed as $row) {
            $amt = Money::fromDecimalString($row->amount ?? '0.00');
            $alloc = Money::fromDecimalString($row->allocated_amount ?? '0.00');
            $unalloc = $row->unallocated_amount !== null
                ? Money::fromDecimalString($row->unallocated_amount)
                : Money::maxZero(Money::sub($amt, $alloc));

            $totalPaid = Money::add($totalPaid, $amt);
            $totalAllocated = Money::add($totalAllocated, $alloc);
            $totalUnallocated = Money::add($totalUnallocated, $unalloc);
        }

        $account = StudentAccount::where('student_profile_id', $student->id)->first();

        $formatted = $paginator->getCollection()->map(fn (Payment $p) => [
            'id' => $p->id,
            'receipt_number' => $p->receipt_number ?: 'RCP-'.str_pad((string) $p->id, 6, '0', STR_PAD_LEFT),
            'reference_number' => $p->reference_number,
            'external_reference' => $p->external_reference,
            'payment_method' => $p->payment_method,
            'payment_method_label' => $p->methodLabel(),
            'payment_date' => $p->payment_date?->format('Y-m-d'),
            'recorded_at' => $p->recorded_at?->toIso8601String() ?? $p->created_at?->toIso8601String(),
            'amount' => Money::toFloat($p->amount),
            'allocated_amount' => Money::toFloat($p->allocated_amount ?? '0.00'),
            'unallocated_amount' => Money::toFloat($p->unallocated_amount ?? '0.00'),
            'currency' => $p->currency ?: $currency,
            'description' => $p->description,
            'remarks' => $p->remarks,
            'status' => $p->status,
            'status_label' => $p->statusLabel(),
            'verification_status' => $p->verification_status ?: 'manual_entry',
            'verification_label' => PaymentVerificationStatus::labelFor($p->verification_status),
            'allocations_count' => $p->relationLoaded('allocations') ? $p->allocations->count() : (int) ($p->allocations_count ?? 0),
            'allocations' => $p->allocations->map(fn ($alloc) => [
                'id' => $alloc->id,
                'invoice_id' => $alloc->invoice_id,
                'invoice_number' => $alloc->invoice?->invoice_number ?: 'INV-'.str_pad((string) $alloc->invoice_id, 6, '0', STR_PAD_LEFT),
                'invoice_description' => $alloc->invoice?->description,
                'amount' => Money::toFloat($alloc->amount),
                'allocated_at' => $alloc->allocated_at?->toIso8601String(),
            ])->values()->all(),
        ])->values()->all();

        return [
            'has_profile' => true,
            'currency' => $account?->currency ?: $currency,
            'account_number' => $account?->account_number,
            'summary' => [
                'total_paid' => Money::toFloat($totalPaid),
                'total_allocated' => Money::toFloat($totalAllocated),
                'unallocated_amount' => Money::toFloat($totalUnallocated),
                'payments_count' => $allConfirmed->count(),
            ],
            'payments' => $formatted,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'filters' => [
                'payment_methods' => PaymentMethod::filterOptions(),
            ],
        ];
    }

    /**
     * Authoritative self-scoped Student Portal receipt / payment detail.
     *
     * @return array<string, mixed>
     */
    public function getMyPaymentReceipt(User $user, Payment $payment): array
    {
        $student = $this->resolveStudent($user);
        if (! $student || (int) $payment->student_profile_id !== (int) $student->id || $payment->status !== PaymentStatus::COMPLETED->value) {
            abort(403, 'Unauthorized access to payment receipt.');
        }

        $payment->load([
            'studentAccount:id,student_profile_id,account_number,currency,status',
            'allocations' => fn ($q) => $q->with([
                'invoice:id,invoice_number,description,amount,amount_paid,balance,status',
            ])->orderBy('id'),
            'processor:id,name',
        ]);

        $instituteName = Setting::get('institution_name') ?: 'Emining Training Institute';
        $instituteEmail = Setting::get('institution_email');
        $institutePhone = Setting::get('institution_phone');

        return [
            'institute' => [
                'name' => $instituteName,
                'email' => $instituteEmail,
                'phone' => $institutePhone,
            ],
            'payment' => [
                'id' => $payment->id,
                'receipt_number' => $payment->receipt_number ?: 'RCP-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
                'reference_number' => $payment->reference_number,
                'external_reference' => $payment->external_reference,
                'payment_method' => $payment->payment_method,
                'payment_method_label' => $payment->methodLabel(),
                'payment_date' => $payment->payment_date?->format('Y-m-d'),
                'recorded_at' => $payment->recorded_at?->toIso8601String() ?? $payment->created_at?->toIso8601String(),
                'currency' => $payment->currency ?: 'KES',
                'amount' => Money::toFloat($payment->amount),
                'allocated_amount' => Money::toFloat($payment->allocated_amount ?? '0.00'),
                'unallocated_amount' => Money::toFloat($payment->unallocated_amount ?? '0.00'),
                'status' => $payment->status,
                'status_label' => $payment->statusLabel(),
                'verification_status' => $payment->verification_status ?: 'manual_entry',
                'verification_label' => PaymentVerificationStatus::labelFor($payment->verification_status),
                'description' => $payment->description,
                'remarks' => $payment->remarks,
                'student_name' => $payment->student_name_snapshot ?: trim($student->first_name.' '.$student->last_name),
                'admission_number' => $payment->admission_number_snapshot ?: $student->admission_number,
                'account_number' => $payment->studentAccount?->account_number,
                'recorded_by' => $payment->processor?->name,
                'allocations' => $payment->allocations->map(fn ($alloc) => [
                    'id' => $alloc->id,
                    'invoice_id' => $alloc->invoice_id,
                    'invoice_number' => $alloc->invoice?->invoice_number ?: 'INV-'.str_pad((string) $alloc->invoice_id, 6, '0', STR_PAD_LEFT),
                    'invoice_description' => $alloc->invoice?->description,
                    'invoice_amount' => $alloc->invoice ? Money::toFloat($alloc->invoice->amount) : null,
                    'invoice_balance_after' => $alloc->invoice ? Money::toFloat($alloc->invoice->balance) : null,
                    'amount' => Money::toFloat($alloc->amount),
                    'allocated_at' => $alloc->allocated_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ];
    }

    /**
     * Merge immutable payment allocations with legacy direct payments cleanly without double counting.
     *
     * @return array<int, array<string, mixed>>
     */
    private function mergeInvoicePaymentsForStudent(Invoice $invoice): array
    {
        $entries = [];
        $seenIds = [];

        foreach ($invoice->allocations as $alloc) {
            $pmt = $alloc->payment;
            if (! $pmt || $pmt->status !== PaymentStatus::COMPLETED->value) {
                continue;
            }
            $seenIds[] = (int) $pmt->id;
            $entries[] = [
                'id' => $pmt->id,
                'receipt_number' => $pmt->receipt_number,
                'reference_number' => $pmt->reference_number,
                'payment_method' => $pmt->payment_method,
                'payment_method_label' => $pmt->methodLabel(),
                'payment_date' => $pmt->payment_date?->format('Y-m-d'),
                'amount' => Money::toFloat($alloc->amount),
                'status' => $pmt->status,
            ];
        }

        foreach ($invoice->payments as $p) {
            if (in_array((int) $p->id, $seenIds, true) || $p->status !== PaymentStatus::COMPLETED->value) {
                continue;
            }
            $entries[] = [
                'id' => $p->id,
                'receipt_number' => $p->receipt_number,
                'reference_number' => $p->reference_number,
                'payment_method' => $p->payment_method,
                'payment_method_label' => $p->methodLabel(),
                'payment_date' => $p->payment_date?->format('Y-m-d'),
                'amount' => Money::toFloat($p->amount),
                'status' => $p->status,
            ];
        }

        return $entries;
    }

    /**
     * Authoritative self-scoped Student Portal chronological financial ledger with period opening/closing balances.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMyLedger(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        $currency = Setting::get('currency') ?: 'KES';

        if (! $student) {
            return [
                'has_profile' => false,
                'currency' => $currency,
                'account' => null,
                'student' => null,
                'balance_summary' => null,
                'period_summary' => null,
                'entries' => [],
                'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 25, 'total' => 0],
                'open_invoices' => [],
                'unallocated_payments' => [],
            ];
        }

        $ledger = app(StudentLedgerService::class)->getStudentLedger($student->id, $filters, isStaffViewer: false);

        return array_merge(['has_profile' => true], $ledger);
    }

    /**
     * Self-scoped printable Student Financial Statement (excludes drafts, pending receipts, and sensitive PII).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getMyStatement(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        $currency = Setting::get('currency') ?: 'KES';

        if (! $student) {
            return [
                'has_profile' => false,
                'currency' => $currency,
                'entries' => [],
            ];
        }

        $statement = app(StudentLedgerService::class)->buildStudentStatement($student->id, $filters, isStaffViewer: false);

        return array_merge(['has_profile' => true], $statement);
    }

    /**
     * Stage 8.1: Self-scoped Examination Schedule (only published/authorized statuses for student's approved registered units).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getExaminations(User $user, array $filters = []): array
    {
        $student = $this->resolveStudent($user);
        if (! $student) {
            return [
                'has_profile' => false,
                'summary' => ['total' => 0, 'upcoming' => 0],
                'examinations' => [],
            ];
        }

        $registrations = UnitRegistration::with(['items' => fn ($q) => $q->where('status', 'enrolled')])
            ->where('student_profile_id', $student->id)
            ->where('status', 'approved')
            ->when(! empty($filters['semester_id']), fn ($q) => $q->where('semester_id', (int) $filters['semester_id']))
            ->get(['id', 'academic_year_id', 'semester_id']);

        $termUnitPairs = [];
        foreach ($registrations as $reg) {
            foreach ($reg->items as $item) {
                $termUnitPairs[] = [
                    'unit_id' => (int) $item->unit_id,
                    'academic_year_id' => (int) $reg->academic_year_id,
                    'semester_id' => (int) $reg->semester_id,
                ];
            }
        }

        $approvedRemedials = SupplementarySpecialExam::query()
            ->where('student_profile_id', $student->id)
            ->where('approval_status', 'approved')
            ->get(['id', 'unit_id', 'exam_type', 'exam_period_id', 'exam_paper_id']);

        if ($termUnitPairs === [] && $approvedRemedials->isEmpty()) {
            return [
                'has_profile' => true,
                'summary' => ['total' => 0, 'upcoming' => 0],
                'examinations' => [],
            ];
        }

        $activeClassIds = $student->classes()
            ->wherePivot('status', 'active')
            ->pluck('classes.id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $allowedStatuses = ['scheduled', 'approved', 'in_progress', 'completed', 'marks_entry', 'submitted', 'locked'];
        $directPaperIds = $approvedRemedials->pluck('exam_paper_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $unlinkedRemedials = $approvedRemedials->filter(fn (SupplementarySpecialExam $s) => $s->exam_paper_id === null && $s->exam_period_id !== null)->values();

        $query = ExamPaper::query()
            ->with(['examPeriod.academicYear', 'examPeriod.semester', 'program:id,code,name', 'unit:id,code,name', 'classGroup:id,code,name', 'room:id,name,type'])
            ->whereIn('status', $allowedStatuses)
            ->where(function ($root) use ($termUnitPairs, $activeClassIds, $directPaperIds, $unlinkedRemedials, $filters) {
                if ($termUnitPairs !== []) {
                    $root->orWhere(function ($regularBranch) use ($termUnitPairs, $activeClassIds) {
                        $regularBranch->whereNotIn('exam_type', ['supplementary', 'special', 'retake'])
                            ->where(function ($outer) use ($termUnitPairs) {
                                foreach ($termUnitPairs as $pair) {
                                    $outer->orWhere(function ($sub) use ($pair) {
                                        $sub->where('unit_id', $pair['unit_id'])
                                            ->whereHas('examPeriod', fn ($pq) => $pq
                                                ->where('academic_year_id', $pair['academic_year_id'])
                                                ->where('semester_id', $pair['semester_id'])
                                                ->whereNotIn('status', ['draft', 'cancelled'])
                                            );
                                    });
                                }
                            })
                            ->where(function ($cq) use ($activeClassIds) {
                                $cq->whereNull('class_group_id');
                                if ($activeClassIds !== []) {
                                    $cq->orWhereIn('class_group_id', $activeClassIds);
                                }
                            });
                    });
                }

                if ($directPaperIds !== [] || $unlinkedRemedials->isNotEmpty()) {
                    $root->orWhere(function ($remedialBranch) use ($directPaperIds, $unlinkedRemedials, $activeClassIds, $filters) {
                        $remedialBranch->whereIn('exam_type', ['supplementary', 'special', 'retake'])
                            ->whereHas('examPeriod', fn ($pq) => $pq
                                ->whereNotIn('status', ['draft', 'cancelled'])
                                ->when(! empty($filters['semester_id']), fn ($sq) => $sq->where('semester_id', (int) $filters['semester_id']))
                            )
                            ->where(function ($match) use ($directPaperIds, $unlinkedRemedials, $activeClassIds) {
                                if ($directPaperIds !== []) {
                                    $match->orWhereIn('id', $directPaperIds);
                                }
                                foreach ($unlinkedRemedials as $rem) {
                                    $match->orWhere(function ($sub) use ($rem, $activeClassIds) {
                                        $sub->where('exam_period_id', (int) $rem->exam_period_id)
                                            ->where('unit_id', (int) $rem->unit_id)
                                            ->where('exam_type', (string) $rem->exam_type)
                                            ->where(function ($cq) use ($activeClassIds) {
                                                $cq->whereNull('class_group_id');
                                                if ($activeClassIds !== []) {
                                                    $cq->orWhereIn('class_group_id', $activeClassIds);
                                                }
                                            });
                                    });
                                }
                            });
                    });
                }
            });

        $papers = $query->orderByRaw('CASE WHEN exam_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->get();

        $today = now()->toDateString();
        $formatted = $papers->map(fn (ExamPaper $paper) => [
            'id' => $paper->id,
            'reference_number' => $paper->reference_number,
            'title' => $paper->title ?: ($paper->unit?->code.' - '.$paper->unit?->name),
            'exam_type' => $paper->typeEnum()->value,
            'exam_type_label' => $paper->typeEnum()->label(),
            'exam_period' => $paper->examPeriod?->name,
            'academic_year' => $paper->examPeriod?->academicYear?->name,
            'semester' => $paper->examPeriod?->semester?->name,
            'unit' => $paper->unit ? ['id' => $paper->unit->id, 'code' => $paper->unit->code, 'name' => $paper->unit->name] : null,
            'class_group' => $paper->classGroup ? ['id' => $paper->classGroup->id, 'code' => $paper->classGroup->code, 'name' => $paper->classGroup->name] : null,
            'exam_date' => $paper->exam_date?->format('Y-m-d'),
            'start_time' => $paper->start_time ? substr((string) $paper->start_time, 0, 5) : null,
            'end_time' => $paper->end_time ? substr((string) $paper->end_time, 0, 5) : null,
            'duration_minutes' => $paper->duration_minutes,
            'venue' => $paper->venue ?: $paper->room?->name,
            'max_score' => $paper->max_score,
            'instructions' => $paper->instructions,
            'status' => $paper->statusEnum()->value,
            'status_label' => $paper->statusEnum()->label(),
            'is_upcoming' => $paper->exam_date && $paper->exam_date->format('Y-m-d') >= $today,
        ])->values();

        return [
            'has_profile' => true,
            'summary' => [
                'total' => $formatted->count(),
                'upcoming' => $formatted->where('is_upcoming', true)->count(),
            ],
            'examinations' => $formatted->all(),
        ];
    }
}
