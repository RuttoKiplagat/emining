<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\TeacherAssignmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExamPaperRequest;
use App\Http\Requests\UpdateExamPaperRequest;
use App\Http\Resources\ExamMarkResource;
use App\Http\Resources\ExamPaperResource;
use App\Http\Resources\ExamPeriodResource;
use App\Models\AcademicYear;
use App\Models\AuditLog;
use App\Models\ClassGroup;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\Program;
use App\Models\Room;
use App\Models\Semester;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Services\ExaminationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;

class ExamPaperController extends Controller
{
    public function __construct(protected ExaminationService $examService) {}

    public function lookups(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ExamPaper::class);

        $academicYears = AcademicYear::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'start_date', 'end_date', 'is_current']);

        $semesters = Semester::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'start_date', 'end_date', 'is_current']);

        $periods = ExamPeriod::query()
            ->with(['academicYear:id,code,name', 'semester:id,code,name'])
            ->orderByDesc('start_date')
            ->get();

        $programs = Program::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'level', 'department_id']);

        $units = Unit::query()
            ->where('is_active', true)
            ->with('programs:id')
            ->orderBy('code')
            ->get(['id', 'department_id', 'code', 'name', 'credit_hours', 'type'])
            ->map(fn (Unit $unit) => [
                'id' => $unit->id,
                'department_id' => $unit->department_id,
                'code' => $unit->code,
                'name' => $unit->name,
                'credit_hours' => $unit->credit_hours,
                'type' => $unit->type,
                'program_ids' => $unit->programs->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            ]);

        $classes = ClassGroup::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'capacity']);

        $rooms = Room::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'capacity', 'type']);

        $teachers = TeacherProfile::query()
            ->where('status', 'active')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'employee_number', 'first_name', 'last_name']);

        return response()->json([
            'success' => true,
            'data' => [
                'academic_years' => $academicYears,
                'semesters' => $semesters,
                'exam_periods' => ExamPeriodResource::collection($periods)->resolve($request),
                'programs' => $programs,
                'units' => $units,
                'classes' => $classes,
                'rooms' => $rooms,
                'teachers' => $teachers->map(fn (TeacherProfile $t) => [
                    'id' => $t->id,
                    'employee_number' => $t->employee_number,
                    'full_name' => trim(($t->first_name ?? '').' '.($t->last_name ?? '')),
                ]),
                'exam_types' => ExamType::options(),
                'paper_statuses' => ExamPaperStatus::schedulingOptions(),
                'period_statuses' => ExamPeriodStatus::options(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ExamPaper::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'exam_period_id' => ['nullable', 'integer', 'min:1'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'unit_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
            'room_id' => ['nullable', 'integer', 'min:1'],
            'exam_type' => ['nullable', 'string', 'max:40'],
            'status' => ['nullable', 'string', 'max:40'],
            'exam_date' => ['nullable', 'date'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
            'marks_progress' => ['nullable', 'string', 'in:all,not_started,in_progress,submitted,locked,incomplete'],
            'incomplete_only' => ['nullable', 'boolean'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $user = $request->user();
        $isManager = $user->isSuperAdmin() || $user->hasAnyPermission([
            'exams.manage_papers',
            'exams.manage_periods',
            'exams.view_all',
            'examinations.view_all',
        ]);

        $query = ExamPaper::query()->with(array_merge(
            $this->examService->paperDetailRelations(),
            ['marks:id,exam_paper_id,student_profile_id,score,is_absent,irregularity_reported,entry_status,deleted_at']
        ));

        // Strict teacher scope if non-manager teacher requests exam papers
        if (! $isManager && ($user->hasRole('teacher') || $user->teacherProfile)) {
            $teacher = $user->teacherProfile;
            if (! $teacher) {
                return response()->json([
                    'success' => true,
                    'data' => [],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0],
                    'stats' => ['total' => 0, 'draft' => 0, 'scheduled' => 0, 'approved' => 0, 'in_progress' => 0, 'completed' => 0, 'cancelled' => 0],
                ]);
            }

            $assignments = TeacherAssignment::where('teacher_profile_id', $teacher->id)
                ->where('status', TeacherAssignmentStatus::ACTIVE->value)
                ->get(['unit_id', 'semester_id', 'class_group_id']);

            $query->where(function ($tq) use ($teacher, $assignments) {
                $tq->where('invigilator_id', $teacher->id);
                foreach ($assignments as $asgn) {
                    $tq->orWhere(function ($sub) use ($asgn) {
                        $sub->where('unit_id', $asgn->unit_id)
                            ->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $asgn->semester_id))
                            ->where(function ($cq) use ($asgn) {
                                $cq->whereNull('class_group_id')
                                    ->orWhere('class_group_id', $asgn->class_group_id);
                            });
                    });
                }
            })->where('status', '!=', ExamPaperStatus::DRAFT->value);
        }

        if (! empty($filters['exam_period_id'])) {
            $query->where('exam_period_id', (int) $filters['exam_period_id']);
        }
        if (! empty($filters['academic_year_id'])) {
            $ayId = (int) $filters['academic_year_id'];
            $query->whereHas('examPeriod', fn ($pq) => $pq->where('academic_year_id', $ayId));
        }
        if (! empty($filters['semester_id'])) {
            $semId = (int) $filters['semester_id'];
            $query->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $semId));
        }
        if (! empty($filters['program_id'])) {
            $query->where('program_id', (int) $filters['program_id']);
        }
        if (! empty($filters['unit_id'])) {
            $query->where('unit_id', (int) $filters['unit_id']);
        }
        if (! empty($filters['class_group_id'])) {
            $query->where('class_group_id', (int) $filters['class_group_id']);
        }
        if (! empty($filters['room_id'])) {
            $query->where('room_id', (int) $filters['room_id']);
        }
        if (! empty($filters['exam_type']) && $filters['exam_type'] !== 'all') {
            $query->where('exam_type', $filters['exam_type']);
        }
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['exam_date'])) {
            $query->whereDate('exam_date', $filters['exam_date']);
        }
        if (! empty($filters['date_from'])) {
            $query->whereDate('exam_date', '>=', $filters['date_from']);
        }
        if (! empty($filters['date_to'])) {
            $query->whereDate('exam_date', '<=', $filters['date_to']);
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($sq) use ($term) {
                $sq->where('reference_number', 'like', "%{$term}%")
                    ->orWhere('title', 'like', "%{$term}%")
                    ->orWhere('venue', 'like', "%{$term}%")
                    ->orWhereHas('unit', fn ($uq) => $uq->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))
                    ->orWhereHas('examPeriod', fn ($pq) => $pq->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%"));
            });
        }

        $statsQuery = $isManager
            ? ExamPaper::query()->when(! empty($filters['exam_period_id']), fn ($q) => $q->where('exam_period_id', (int) $filters['exam_period_id']))
            : (clone $query)->setEagerLoads([])->reorder();
        $counts = $statsQuery->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $stats = [
            'total' => array_sum(array_map('intval', $counts)),
            'draft' => (int) ($counts['draft'] ?? 0),
            'scheduled' => (int) ($counts['scheduled'] ?? 0),
            'approved' => (int) ($counts['approved'] ?? 0),
            'in_progress' => (int) ($counts['in_progress'] ?? 0),
            'completed' => (int) ($counts['completed'] ?? 0),
            'marks_entry' => (int) ($counts['marks_entry'] ?? 0),
            'submitted' => (int) ($counts['submitted'] ?? 0),
            'locked' => (int) ($counts['locked'] ?? 0),
            'cancelled' => (int) ($counts['cancelled'] ?? 0),
        ];

        $query->orderByRaw('CASE WHEN exam_date IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('exam_date')
            ->orderBy('start_time')
            ->orderByDesc('id');

        $marksProgressFilter = $filters['marks_progress'] ?? null;
        $incompleteOnly = filter_var($filters['incomplete_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        if (($marksProgressFilter && $marksProgressFilter !== 'all') || $incompleteOnly) {
            $allMatching = $query->get();
            $this->examService->attachMarksSummaries($allMatching);
            $filteredItems = $allMatching->filter(function (ExamPaper $paper) use ($marksProgressFilter, $incompleteOnly) {
                $summary = $paper->getAttribute('computed_marks_summary') ?? $this->examService->buildMarksSummary($paper);
                $paper->setAttribute('computed_marks_summary', $summary);

                if ($incompleteOnly) {
                    $status = $paper->statusEnum();
                    if ($status === ExamPaperStatus::CANCELLED || $status === ExamPaperStatus::DRAFT) {
                        return false;
                    }
                    if ($summary['entry_progress_status'] === 'locked') {
                        return false;
                    }

                    return $summary['missing_count'] > 0 || $summary['entry_progress_status'] !== 'submitted';
                }

                if ($marksProgressFilter === 'incomplete') {
                    return $paper->statusEnum() !== ExamPaperStatus::CANCELLED
                        && $paper->statusEnum() !== ExamPaperStatus::DRAFT
                        && ($summary['missing_count'] > 0 || in_array($summary['entry_progress_status'], ['not_started', 'in_progress'], true));
                }

                return $summary['entry_progress_status'] === $marksProgressFilter;
            })->values();

            if ($request->has('page') || $request->has('per_page')) {
                $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
                $page = max(1, (int) $request->integer('page', 1));
                $slice = $filteredItems->forPage($page, $perPage)->values();
                $paginator = new LengthAwarePaginator(
                    $slice,
                    $filteredItems->count(),
                    $perPage,
                    $page,
                    ['path' => $request->url(), 'query' => $request->query()]
                );

                return response()->json([
                    'success' => true,
                    'data' => ExamPaperResource::collection($paginator->items())->resolve($request),
                    'meta' => [
                        'current_page' => $paginator->currentPage(),
                        'last_page' => $paginator->lastPage(),
                        'per_page' => $paginator->perPage(),
                        'total' => $paginator->total(),
                        'from' => $paginator->firstItem(),
                        'to' => $paginator->lastItem(),
                    ],
                    'stats' => $stats,
                ]);
            }

            return response()->json([
                'success' => true,
                'data' => ExamPaperResource::collection($filteredItems)->resolve($request),
                'stats' => $stats,
            ]);
        }

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
            $paginator = $query->paginate($perPage);
            $this->examService->attachMarksSummaries($paginator->getCollection());

            return response()->json([
                'success' => true,
                'data' => ExamPaperResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
                'stats' => $stats,
            ]);
        }

        $items = $query->get();
        $this->examService->attachMarksSummaries($items);

        return response()->json([
            'success' => true,
            'data' => ExamPaperResource::collection($items)->resolve($request),
            'stats' => $stats,
        ]);
    }

    public function store(StoreExamPaperRequest $request): JsonResponse
    {
        $paper = $this->examService->createExamPaper(
            $request->validated(),
            (int) $request->user()->id
        );

        return response()->json([
            'success' => true,
            'data' => ExamPaperResource::make($paper)->resolve($request),
            'message' => 'Exam paper created successfully',
        ], 201);
    }

    public function show(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('view', $examPaper);

        $examPaper->load(array_merge($this->examService->paperDetailRelations(), ['marks.student.user:id,name,username,email']));
        $eligibleStudents = $this->examService->getEligibleStudents($examPaper)->load('user:id,name,username,email');

        $user = $request->user();
        $canViewSensitivePii = $user && ($user->isSuperAdmin() || $user->hasPermission('students.view_all'));
        if (! $canViewSensitivePii) {
            $sensitiveFields = ['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'];
            $eligibleStudents->each->makeHidden($sensitiveFields);
            $examPaper->marks->each(function ($mark) use ($sensitiveFields) {
                if ($mark->student) {
                    $mark->student->makeHidden($sensitiveFields);
                }
            });
        }

        $semesterId = $examPaper->examPeriod?->semester_id;
        $assignedTeachers = TeacherAssignment::with(['teacherProfile:id,employee_number,first_name,last_name', 'classGroup:id,code,name'])
            ->where('unit_id', $examPaper->unit_id)
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($examPaper->class_group_id, fn ($q, $cId) => $q->where('class_group_id', $cId))
            ->where('status', TeacherAssignmentStatus::ACTIVE->value)
            ->get()
            ->map(fn (TeacherAssignment $ta) => [
                'id' => $ta->teacherProfile?->id,
                'employee_number' => $ta->teacherProfile?->employee_number,
                'full_name' => $ta->teacherProfile ? trim(($ta->teacherProfile->first_name ?? '').' '.($ta->teacherProfile->last_name ?? '')) : null,
                'class_group' => $ta->classGroup?->name,
            ])
            ->values()
            ->all();

        $auditHistory = [];
        if ($user && ($user->isSuperAdmin() || $user->hasAnyPermission(['exams.manage_papers', 'exams.manage_periods', 'examinations.approve_results', 'audit.view']))) {
            $auditHistory = AuditLog::with('user:id,name,username')
                ->where('auditable_type', ExamPaper::class)
                ->where('auditable_id', $examPaper->id)
                ->orderByDesc('id')
                ->limit(30)
                ->get()
                ->map(fn (AuditLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'description' => $log->description,
                    'old_values' => $log->old_values,
                    'new_values' => $log->new_values,
                    'actor' => $log->user ? ['id' => $log->user->id, 'name' => $log->user->name, 'username' => $log->user->username] : null,
                    'created_at' => $log->created_at?->toIso8601String(),
                ])
                ->values()
                ->all();
        }

        $marksSummary = $this->examService->buildMarksSummary($examPaper, $eligibleStudents);
        $examPaper->setAttribute('computed_marks_summary', $marksSummary);

        $paperPayload = array_merge(
            ExamPaperResource::make($examPaper)->resolve($request),
            [
                'marks' => ExamMarkResource::collection($examPaper->marks->values())->resolve($request),
                'assigned_teachers' => $assignedTeachers,
            ]
        );

        return response()->json([
            'success' => true,
            'data' => [
                'exam_paper' => $paperPayload,
                'eligible_students' => $eligibleStudents,
                'marks_summary' => $marksSummary,
                'audit_history' => $auditHistory,
            ],
        ]);
    }

    public function candidates(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('viewCandidates', $examPaper);

        $roster = $this->examService->getCandidateRoster($examPaper, $request->user());
        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return response()->json([
            'success' => true,
            'data' => [
                'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
                'candidates' => $roster['candidates'],
                'marks_summary' => $roster['marks_summary'],
                'capabilities' => $roster['capabilities'],
            ],
        ]);
    }

    public function update(UpdateExamPaperRequest $request, ExamPaper $examPaper): JsonResponse
    {
        $overrideLock = (bool) $request->user()?->hasPermission('examination.override_lock');

        $updated = $this->examService->updateExamPaper(
            $examPaper,
            $request->validated(),
            (int) $request->user()->id,
            $overrideLock
        );

        return response()->json([
            'success' => true,
            'message' => 'Exam paper updated successfully',
            'data' => ExamPaperResource::make($updated)->resolve($request),
        ]);
    }

    public function transition(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('transition', $examPaper);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_column(ExamPaperStatus::cases(), 'value'))],
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $overrideLock = (bool) $request->user()?->hasPermission('examination.override_lock');

        $updated = $this->examService->transitionExamPaper(
            $examPaper,
            $validated['status'],
            (int) $request->user()->id,
            $validated['reason'] ?? null,
            $overrideLock
        );

        return response()->json([
            'success' => true,
            'message' => "Examination status updated to {$updated->statusEnum()->label()}.",
            'data' => ExamPaperResource::make($updated)->resolve($request),
        ]);
    }

    public function submitMarks(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('score', $examPaper);

        $validated = $request->validate([
            'mode' => ['nullable', 'string', 'in:draft,submitted,override'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'marks' => ['required', 'array'],
            'marks.*.student_profile_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'marks.*.score' => ['nullable', 'numeric'],
            'marks.*.is_absent' => ['nullable', 'boolean'],
            'marks.*.irregularity_reported' => ['nullable', 'boolean'],
            'marks.*.remarks' => ['nullable', 'string', 'max:500'],
        ]);

        $user = $request->user();
        $mode = $validated['mode'] ?? 'legacy_submit';
        $overrideLock = $user->isSuperAdmin() || $user->hasPermission('examination.override_lock');
        $isLecturerActor = ! ($user->isSuperAdmin() || $user->hasAnyPermission([
            'exams.manage_papers',
            'exams.manage_periods',
            'examination.override_lock',
            'examinations.approve_results',
        ]));

        if ($mode === 'legacy_submit') {
            $this->examService->saveMarks(
                $examPaper,
                $validated['marks'],
                (int) $user->id,
                'legacy_submit',
                $overrideLock,
                $validated['override_reason'] ?? null,
                $isLecturerActor
            );

            return response()->json([
                'success' => true,
                'message' => 'Marks submitted successfully',
            ]);
        }

        $roster = $this->examService->saveMarks(
            $examPaper,
            $validated['marks'],
            (int) $user->id,
            $mode,
            $overrideLock,
            $validated['override_reason'] ?? null,
            $isLecturerActor
        );

        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return response()->json([
            'success' => true,
            'message' => match ($mode) {
                'draft' => 'Draft marks saved successfully.',
                'override' => 'Exam marks updated via authorized override correction.',
                default => 'Examination marks submitted successfully.',
            },
            'data' => [
                'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
                'candidates' => $roster['candidates'],
                'marks_summary' => $roster['marks_summary'],
                'capabilities' => $roster['capabilities'],
            ],
        ]);
    }

    public function lockMarks(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('lockMarks', $examPaper);

        $roster = $this->examService->lockExamMarks($examPaper, (int) $request->user()->id);
        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return response()->json([
            'success' => true,
            'message' => 'Examination marks verified and locked successfully.',
            'data' => [
                'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
                'candidates' => $roster['candidates'],
                'marks_summary' => $roster['marks_summary'],
                'capabilities' => $roster['capabilities'],
            ],
        ]);
    }

    public function reopenMarks(Request $request, ExamPaper $examPaper): JsonResponse
    {
        Gate::authorize('overrideMarks', $examPaper);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $roster = $this->examService->reopenExamMarks($examPaper, (int) $request->user()->id, $validated['reason']);
        $paperModel = $roster['exam_paper'];
        $paperModel->setAttribute('computed_marks_summary', $roster['marks_summary']);

        return response()->json([
            'success' => true,
            'message' => 'Examination marks reopened for correction.',
            'data' => [
                'exam_paper' => ExamPaperResource::make($paperModel)->resolve($request),
                'candidates' => $roster['candidates'],
                'marks_summary' => $roster['marks_summary'],
                'capabilities' => $roster['capabilities'],
            ],
        ]);
    }
}
