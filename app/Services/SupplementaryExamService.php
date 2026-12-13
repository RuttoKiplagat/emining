<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\FeeType;
use App\Enums\InvoiceStatus;
use App\Enums\ResultApprovalStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\FeeStructure;
use App\Models\GradingScheme;
use App\Models\GradingSchemeRule;
use App\Models\Invoice;
use App\Models\InvoiceFeeLock;
use App\Models\Program;
use App\Models\Room;
use App\Models\Semester;
use App\Models\Setting;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\SupplementarySpecialExam;
use App\Models\TeacherProfile;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplementaryExamService
{
    public function __construct(
        protected AuditService $auditService,
        protected ExaminationService $examinationService,
        protected ResultConsolidationService $consolidationService,
        protected StudentAccountService $accountService,
        protected StudentInvoiceService $invoiceService
    ) {}

    /**
     * Return dropdown lookups & institutional fee configuration for Stage 8.6 workspaces.
     *
     * @return array<string, mixed>
     */
    public function getLookups(User $viewer): array
    {
        $academicYears = AcademicYear::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'is_current']);

        $semesters = Semester::query()
            ->where('is_active', true)
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'is_current']);

        $examPeriods = ExamPeriod::query()
            ->with(['academicYear:id,code,name', 'semester:id,code,name'])
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'academic_year_id', 'semester_id', 'start_date', 'end_date', 'status']);

        $remedialPapers = ExamPaper::query()
            ->with(['examPeriod:id,code,name,academic_year_id,semester_id', 'unit:id,code,name', 'room:id,name'])
            ->whereIn('exam_type', ['supplementary', 'special', 'retake'])
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        $programs = Program::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name']);

        $units = Unit::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'credit_hours']);

        $classes = ClassGroup::query()
            ->where('is_active', true)
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id']);

        $rooms = Room::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'capacity', 'type']);

        $teachers = TeacherProfile::query()
            ->where('status', 'active')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'employee_number', 'first_name', 'last_name'])
            ->map(fn (TeacherProfile $t) => [
                'id' => $t->id,
                'employee_number' => $t->employee_number,
                'full_name' => trim(($t->first_name ?? '').' '.($t->last_name ?? '')),
            ]);

        $schemes = GradingScheme::query()
            ->where('is_active', true)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get(['id', 'name', 'program_id', 'is_default', 'min_exam_pass_percentage', 'supplementary_max_grade', 'retake_max_grade']);

        $examFeeStructures = FeeStructure::query()
            ->where('is_active', true)
            ->where('type', FeeType::EXAM->value)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'amount', 'currency', 'is_mandatory']);

        return [
            'academic_years' => $academicYears,
            'semesters' => $semesters,
            'exam_periods' => $examPeriods,
            'remedial_papers' => $remedialPapers,
            'programs' => $programs,
            'units' => $units,
            'classes' => $classes,
            'rooms' => $rooms,
            'teachers' => $teachers,
            'grading_schemes' => $schemes,
            'exam_fee_structures' => $examFeeStructures,
            'fee_policy' => $this->getFeePolicySettings(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getFeePolicySettings(): array
    {
        $raw = Setting::query()
            ->whereIn('key', [
                'supplementary_fee_structure_id',
                'special_fee_structure_id',
                'retake_fee_structure_id',
                'require_supplementary_fee_clearance',
                'currency',
            ])
            ->pluck('value', 'key');

        $parseId = static fn ($val): ?int => ($val !== null && trim((string) $val) !== '' && is_numeric($val) && (int) $val > 0)
            ? (int) $val
            : null;

        return [
            'supplementary_fee_structure_id' => $parseId($raw['supplementary_fee_structure_id'] ?? null),
            'special_fee_structure_id' => $parseId($raw['special_fee_structure_id'] ?? null),
            'retake_fee_structure_id' => $parseId($raw['retake_fee_structure_id'] ?? null),
            'require_fee_clearance' => filter_var($raw['require_supplementary_fee_clearance'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'currency' => (string) ($raw['currency'] ?? 'KES'),
        ];
    }

    /**
     * Identify and classify students across approved/published unit results for Supplementary, Special, or Retake eligibility.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getEligibilityList(array $filters = []): array
    {
        $query = StudentUnitResult::query()
            ->with([
                'studentProfile:id,user_id,admission_number,first_name,last_name,program_id,status',
                'studentProfile.program:id,code,name',
                'unit:id,code,name,credit_hours',
                'semester:id,academic_year_id,code,name',
                'semester.academicYear:id,code,name',
                'supplementaryExams' => fn ($q) => $q->orderBy('attempt_number')->orderBy('id'),
            ])
            ->where(function ($q) {
                $q->where('is_published', true)
                    ->orWhere('approval_status', ResultApprovalStatus::APPROVED->value);
            });

        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['academic_year_id'])) {
            $ayId = (int) $filters['academic_year_id'];
            $query->whereHas('semester', fn ($sq) => $sq->where('academic_year_id', $ayId));
        }
        if (! empty($filters['unit_id'])) {
            $query->where('unit_id', (int) $filters['unit_id']);
        }
        if (! empty($filters['program_id'])) {
            $progId = (int) $filters['program_id'];
            $query->whereHas('studentProfile', fn ($spq) => $spq->where('program_id', $progId));
        }
        if (! empty($filters['class_group_id'])) {
            $cgId = (int) $filters['class_group_id'];
            $query->whereHas('studentProfile.classes', fn ($cq) => $cq->where('classes.id', $cgId));
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->whereHas('studentProfile', function ($spq) use ($term) {
                    $spq->where('admission_number', 'like', "%{$term}%")
                        ->orWhere('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%");
                })->orWhereHas('unit', function ($uq) use ($term) {
                    $uq->where('code', 'like', "%{$term}%")
                        ->orWhere('name', 'like', "%{$term}%");
                });
            });
        }

        $allResults = $query->orderByDesc('semester_id')->orderBy('unit_id')->orderBy('student_profile_id')->get();

        $stats = [
            'supplementary_eligible' => 0,
            'special_eligible' => 0,
            'retake_eligible' => 0,
            'already_registered' => 0,
            'ineligible_withheld' => 0,
            'ineligible_incomplete' => 0,
            'ineligible_passed' => 0,
        ];

        $evaluated = [];
        $categoryFilter = ! empty($filters['category']) && $filters['category'] !== 'all'
            ? (string) $filters['category']
            : 'actionable';

        foreach ($allResults as $res) {
            $eval = $this->evaluateResultEligibility($res, $res->supplementaryExams);
            $cat = $eval['category'];
            if (isset($stats[$cat])) {
                $stats[$cat]++;
            }

            if ($categoryFilter === 'actionable') {
                if (! in_array($cat, ['supplementary_eligible', 'special_eligible', 'retake_eligible', 'already_registered', 'ineligible_withheld', 'ineligible_incomplete'], true)) {
                    continue;
                }
            } elseif ($categoryFilter !== 'any' && $cat !== $categoryFilter) {
                continue;
            }

            $evaluated[] = [
                'student_unit_result_id' => $res->id,
                'student_profile_id' => $res->student_profile_id,
                'student' => $res->studentProfile ? [
                    'id' => $res->studentProfile->id,
                    'admission_number' => $res->studentProfile->admission_number,
                    'full_name' => trim(($res->studentProfile->first_name ?? '').' '.($res->studentProfile->last_name ?? '')),
                    'program' => $res->studentProfile->program ? [
                        'id' => $res->studentProfile->program->id,
                        'code' => $res->studentProfile->program->code,
                        'name' => $res->studentProfile->program->name,
                    ] : null,
                ] : null,
                'unit' => $res->unit ? [
                    'id' => $res->unit->id,
                    'code' => $res->unit->code,
                    'name' => $res->unit->name,
                    'credit_hours' => (float) $res->unit->credit_hours,
                ] : null,
                'semester' => $res->semester ? [
                    'id' => $res->semester->id,
                    'name' => $res->semester->name,
                    'academic_year' => $res->semester->academicYear?->name,
                ] : null,
                'coursework_score' => (string) $res->coursework_score,
                'exam_score' => (string) $res->exam_score,
                'total_score' => (string) $res->total_score,
                'grade' => $res->grade,
                'result_status' => $res->result_status,
                'is_published' => (bool) $res->is_published,
                'eligibility' => $eval,
                'attempts_count' => $res->supplementaryExams->count(),
            ];
        }

        $page = max(1, (int) ($filters['page'] ?? 1));
        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        $total = count($evaluated);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $offset = ($page - 1) * $perPage;
        $slice = array_slice($evaluated, $offset, $perPage);

        return [
            'items' => $slice,
            'stats' => $stats,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
                'from' => $total > 0 ? $offset + 1 : 0,
                'to' => min($total, $offset + count($slice)),
            ],
        ];
    }

    /**
     * Evaluate deterministic Stage 8.6 eligibility for a single StudentUnitResult.
     *
     * @param  Collection<int, SupplementarySpecialExam>|null  $attempts
     * @return array<string, mixed>
     */
    public function evaluateResultEligibility(StudentUnitResult $result, ?Collection $attempts = null): array
    {
        $attempts ??= $result->relationLoaded('supplementaryExams')
            ? $result->supplementaryExams
            : $result->supplementaryExams()->get();

        $status = (string) $result->result_status;

        if (! $result->is_published && $result->approval_status !== ResultApprovalStatus::APPROVED->value) {
            return [
                'is_eligible' => false,
                'category' => 'ineligible_unapproved',
                'eligible_exam_type' => null,
                'next_attempt_number' => null,
                'reason' => 'Primary sitting result has not been approved or published yet.',
                'active_attempt_id' => null,
            ];
        }

        if ($status === 'pass') {
            return [
                'is_eligible' => false,
                'category' => 'ineligible_passed',
                'eligible_exam_type' => null,
                'next_attempt_number' => null,
                'reason' => 'Student has already passed this academic unit.',
                'active_attempt_id' => null,
            ];
        }

        if ($status === 'withheld') {
            return [
                'is_eligible' => false,
                'category' => 'ineligible_withheld',
                'eligible_exam_type' => null,
                'next_attempt_number' => null,
                'reason' => 'Result is withheld due to an examination irregularity hold.',
                'active_attempt_id' => null,
            ];
        }

        if ($status === 'incomplete') {
            return [
                'is_eligible' => false,
                'category' => 'ineligible_incomplete',
                'eligible_exam_type' => null,
                'next_attempt_number' => null,
                'reason' => 'Incomplete result requires missing coursework or examination component marks to be resolved.',
                'active_attempt_id' => null,
            ];
        }

        $activeAttempt = $attempts->first(function (SupplementarySpecialExam $a) {
            if ($a->approval_status === 'pending') {
                return true;
            }
            if ($a->approval_status === 'approved' && $a->revision_status !== 'published') {
                return true;
            }

            return false;
        });

        if ($activeAttempt) {
            return [
                'is_eligible' => false,
                'category' => 'already_registered',
                'eligible_exam_type' => null,
                'next_attempt_number' => null,
                'reason' => sprintf(
                    'Active %s examination attempt #%d already exists (%s / %s).',
                    $activeAttempt->exam_type,
                    (int) $activeAttempt->attempt_number,
                    $activeAttempt->approval_status,
                    $activeAttempt->revision_status
                ),
                'active_attempt_id' => $activeAttempt->id,
                'active_exam_type' => $activeAttempt->exam_type,
                'active_approval_status' => $activeAttempt->approval_status,
                'active_revision_status' => $activeAttempt->revision_status,
            ];
        }

        $nonRejectedCount = $attempts->where('approval_status', '!=', 'rejected')->count();

        if ($status === 'absent') {
            return [
                'is_eligible' => true,
                'category' => 'special_eligible',
                'eligible_exam_type' => 'special',
                'next_attempt_number' => $nonRejectedCount + 1,
                'reason' => 'Absent on primary sitting — eligible for Special Examination request with reason.',
                'active_attempt_id' => null,
            ];
        }

        // status === 'fail'
        $completedSupp = $attempts->first(fn (SupplementarySpecialExam $a) => $a->exam_type === 'supplementary'
            && $a->approval_status === 'approved'
            && $a->revision_status === 'published');

        if ($completedSupp) {
            return [
                'is_eligible' => true,
                'category' => 'retake_eligible',
                'eligible_exam_type' => 'retake',
                'next_attempt_number' => $nonRejectedCount + 1,
                'reason' => 'Previous supplementary examination attempt did not result in a pass — eligible for Retake.',
                'active_attempt_id' => null,
            ];
        }

        return [
            'is_eligible' => true,
            'category' => 'supplementary_eligible',
            'eligible_exam_type' => 'supplementary',
            'next_attempt_number' => 1,
            'reason' => 'Failed primary sitting — eligible for 1st Supplementary Examination (grade capped per scheme).',
            'active_attempt_id' => null,
        ];
    }

    /**
     * Paginated list of Supplementary, Special, and Retake examination records with privacy masking for students.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function listAttempts(array $filters, User $viewer, bool $studentSelfOnly = false): array
    {
        $query = SupplementarySpecialExam::query()
            ->with([
                'studentProfile:id,user_id,admission_number,first_name,last_name,program_id,status',
                'studentProfile.program:id,code,name',
                'unit:id,code,name,credit_hours',
                'semester:id,academic_year_id,code,name',
                'semester.academicYear:id,code,name',
                'examPeriod:id,code,name,academic_year_id,semester_id,start_date,end_date,status',
                'examPaper:id,reference_number,title,exam_period_id,unit_id,exam_type,exam_date,start_time,end_time,room_id,venue,max_score,weight,status',
                'examPaper.room:id,name',
                'result:id,student_profile_id,unit_id,semester_id,coursework_score,exam_score,total_score,grade,grade_point,result_status,is_published,calculation_metadata',
                'invoice:id,invoice_number,student_profile_id,amount,amount_paid,balance,currency,status,due_date',
                'requester:id,name,username',
                'reviewer:id,name,username',
                'calculator:id,name,username',
                'revisionApprover:id,name,username',
                'revisionPublisher:id,name,username',
            ]);

        if ($studentSelfOnly) {
            $studentProfile = $viewer->studentProfile;
            if (! $studentProfile) {
                return [
                    'has_profile' => false,
                    'items' => [],
                    'eligible_for_special_request' => [],
                    'stats' => [
                        'total' => 0,
                        'pending' => 0,
                        'approved' => 0,
                        'rejected' => 0,
                        'published' => 0,
                    ],
                    'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0],
                ];
            }
            $query->where('student_profile_id', $studentProfile->id);
        }

        if (! empty($filters['exam_type']) && $filters['exam_type'] !== 'all') {
            $query->where('exam_type', (string) $filters['exam_type']);
        }
        if (! empty($filters['approval_status']) && $filters['approval_status'] !== 'all') {
            $query->where('approval_status', (string) $filters['approval_status']);
        }
        if (! empty($filters['revision_status']) && $filters['revision_status'] !== 'all') {
            $query->where('revision_status', (string) $filters['revision_status']);
        }
        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['exam_period_id'])) {
            $query->where('exam_period_id', (int) $filters['exam_period_id']);
        }
        if (! empty($filters['exam_paper_id'])) {
            $query->where('exam_paper_id', (int) $filters['exam_paper_id']);
        }
        if (! empty($filters['unit_id'])) {
            $query->where('unit_id', (int) $filters['unit_id']);
        }
        if (! empty($filters['program_id'])) {
            $progId = (int) $filters['program_id'];
            $query->whereHas('studentProfile', fn ($spq) => $spq->where('program_id', $progId));
        }
        if (! empty($filters['search']) && ! $studentSelfOnly) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->whereHas('studentProfile', function ($spq) use ($term) {
                    $spq->where('admission_number', 'like', "%{$term}%")
                        ->orWhere('first_name', 'like', "%{$term}%")
                        ->orWhere('last_name', 'like', "%{$term}%");
                })->orWhereHas('unit', function ($uq) use ($term) {
                    $uq->where('code', 'like', "%{$term}%")
                        ->orWhere('name', 'like', "%{$term}%");
                });
            });
        }

        $statsBase = (clone $query)->setEagerLoads([])->reorder();
        $approvalCounts = (clone $statsBase)->selectRaw('approval_status, COUNT(*) as total')->groupBy('approval_status')->pluck('total', 'approval_status')->all();
        $revisionCounts = (clone $statsBase)->selectRaw('revision_status, COUNT(*) as total')->groupBy('revision_status')->pluck('total', 'revision_status')->all();
        $totalCount = array_sum(array_map('intval', $approvalCounts));

        $stats = $studentSelfOnly ? [
            'total' => $totalCount,
            'pending' => (int) ($approvalCounts['pending'] ?? 0),
            'approved' => (int) ($approvalCounts['approved'] ?? 0),
            'rejected' => (int) ($approvalCounts['rejected'] ?? 0),
            'published' => (int) ($revisionCounts['published'] ?? 0),
        ] : [
            'total' => $totalCount,
            'pending' => (int) ($approvalCounts['pending'] ?? 0),
            'approved' => (int) ($approvalCounts['approved'] ?? 0),
            'rejected' => (int) ($approvalCounts['rejected'] ?? 0),
            'draft_calculated' => (int) ($revisionCounts['draft_calculated'] ?? 0),
            'revision_approved' => (int) ($revisionCounts['approved'] ?? 0),
            'published' => (int) ($revisionCounts['published'] ?? 0),
        ];

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
        /** @var LengthAwarePaginator $paginator */
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        $feePolicy = $this->getFeePolicySettings();
        $paperIds = $paginator->getCollection()->pluck('exam_paper_id')->filter()->unique()->all();
        $studentIds = $paginator->getCollection()->pluck('student_profile_id')->unique()->all();

        $marksLookup = ($paperIds !== [] && $studentIds !== [])
            ? ExamMark::query()
                ->whereIn('exam_paper_id', $paperIds)
                ->whereIn('student_profile_id', $studentIds)
                ->get()
                ->keyBy(fn (ExamMark $m) => $m->exam_paper_id.':'.$m->student_profile_id)
            : collect();

        $formattedItems = $paginator->getCollection()->map(function (SupplementarySpecialExam $row) use ($studentSelfOnly, $feePolicy, $marksLookup) {
            return $this->formatAttemptRecord($row, $studentSelfOnly, $feePolicy, $marksLookup);
        })->values()->all();

        $response = [
            'has_profile' => true,
            'items' => $formattedItems,
            'stats' => $stats,
            'fee_policy' => $feePolicy,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ];

        if ($studentSelfOnly) {
            $studentId = $viewer->studentProfile->id;
            $absentPublished = StudentUnitResult::query()
                ->with(['unit:id,code,name,credit_hours', 'semester:id,academic_year_id,code,name', 'semester.academicYear:id,code,name', 'supplementaryExams'])
                ->where('student_profile_id', $studentId)
                ->where('is_published', true)
                ->where('result_status', 'absent')
                ->get();

            $eligibleForSpecial = [];
            foreach ($absentPublished as $res) {
                $eval = $this->evaluateResultEligibility($res, $res->supplementaryExams);
                if ($eval['is_eligible'] && $eval['eligible_exam_type'] === 'special') {
                    $eligibleForSpecial[] = [
                        'student_unit_result_id' => $res->id,
                        'unit' => $res->unit ? ['id' => $res->unit->id, 'code' => $res->unit->code, 'name' => $res->unit->name] : null,
                        'semester' => $res->semester ? ['id' => $res->semester->id, 'name' => $res->semester->name, 'academic_year' => $res->semester->academicYear?->name] : null,
                        'coursework_score' => (string) $res->coursework_score,
                        'result_status' => $res->result_status,
                    ];
                }
            }
            $response['eligible_for_special_request'] = $eligibleForSpecial;
        }

        return $response;
    }

    /**
     * Format a SupplementarySpecialExam row with trusted finance status and strict student unpublished masking.
     *
     * @param  array<string, mixed>  $feePolicy
     * @param  Collection<string, ExamMark>|null  $marksLookup
     * @return array<string, mixed>
     */
    public function formatAttemptRecord(
        SupplementarySpecialExam $row,
        bool $maskUnpublishedForStudent = false,
        ?array $feePolicy = null,
        ?Collection $marksLookup = null
    ): array {
        $feePolicy ??= $this->getFeePolicySettings();
        $isPublishedRevision = $row->revision_status === 'published';
        $hideRevisionScores = $maskUnpublishedForStudent && ! $isPublishedRevision;

        $paperMark = null;
        if (! $maskUnpublishedForStudent && $row->exam_paper_id) {
            $key = $row->exam_paper_id.':'.$row->student_profile_id;
            $mark = $marksLookup
                ? $marksLookup->get($key)
                : ExamMark::where('exam_paper_id', $row->exam_paper_id)->where('student_profile_id', $row->student_profile_id)->first();

            if ($mark) {
                $paperMark = [
                    'id' => $mark->id,
                    'score' => $mark->score !== null ? (string) $mark->score : null,
                    'max_score' => (string) $mark->max_score,
                    'is_absent' => (bool) $mark->is_absent,
                    'irregularity_reported' => (bool) $mark->irregularity_reported,
                    'entry_status' => $mark->statusEnum()->value,
                ];
            }
        }

        $paperVisibleToStudent = ! $maskUnpublishedForStudent
            || ($row->examPaper && ! in_array($row->examPaper->statusEnum(), [ExamPaperStatus::DRAFT, ExamPaperStatus::CANCELLED], true));

        $attemptHistory = $row->result?->calculation_metadata['attempt_history'] ?? [];

        return [
            'id' => $row->id,
            'student_unit_result_id' => $row->student_unit_result_id,
            'student_profile_id' => $row->student_profile_id,
            'unit_id' => $row->unit_id,
            'semester_id' => $row->semester_id,
            'exam_period_id' => $row->exam_period_id,
            'exam_paper_id' => $paperVisibleToStudent ? $row->exam_paper_id : null,
            'exam_type' => $row->exam_type,
            'attempt_number' => (int) $row->attempt_number,
            'capped_grade' => $row->capped_grade,
            'approval_status' => $row->approval_status,
            'revision_status' => $hideRevisionScores
                ? ($row->revision_status === 'pending_sitting' ? 'pending_sitting' : 'under_review')
                : $row->revision_status,
            'previous_snapshot' => [
                'total_score' => (string) $row->previous_score,
                'coursework_score' => $row->previous_coursework_score !== null ? (string) $row->previous_coursework_score : null,
                'exam_score' => $row->previous_exam_score !== null ? (string) $row->previous_exam_score : null,
                'grade' => $row->previous_grade,
                'grade_point' => $row->previous_grade_point !== null ? (string) $row->previous_grade_point : null,
                'result_status' => $row->previous_result_status,
            ],
            'revised_outcome' => $hideRevisionScores ? null : [
                'exam_score' => $row->new_exam_score !== null ? (string) $row->new_exam_score : null,
                'exam_percentage' => $row->new_exam_percentage !== null ? (string) $row->new_exam_percentage : null,
                'raw_total_score' => $row->raw_total_score !== null ? (string) $row->raw_total_score : null,
                'total_score' => $row->new_score !== null ? (string) $row->new_score : null,
                'grade' => $row->new_grade,
                'grade_point' => $row->new_grade_point !== null ? (string) $row->new_grade_point : null,
                'result_status' => $row->new_result_status,
            ],
            'paper_mark' => $paperMark,
            'request_reason' => $row->request_reason,
            'requested_by' => $row->requester ? ['id' => $row->requester->id, 'name' => $row->requester->name] : null,
            'requested_at' => $row->requested_at?->toIso8601String() ?? $row->created_at?->toIso8601String(),
            'reviewed_by' => $row->reviewer ? ['id' => $row->reviewer->id, 'name' => $row->reviewer->name] : null,
            'reviewed_at' => $row->reviewed_at?->toIso8601String(),
            'review_notes' => $row->review_notes,
            'rejection_reason' => $row->rejection_reason,
            'calculated_by' => (! $maskUnpublishedForStudent && $row->calculator) ? ['id' => $row->calculator->id, 'name' => $row->calculator->name] : null,
            'calculated_at' => ! $maskUnpublishedForStudent ? $row->calculated_at?->toIso8601String() : null,
            'revision_approved_by' => (! $maskUnpublishedForStudent && $row->revisionApprover) ? ['id' => $row->revisionApprover->id, 'name' => $row->revisionApprover->name] : null,
            'revision_approved_at' => ! $maskUnpublishedForStudent ? $row->revision_approved_at?->toIso8601String() : null,
            'revision_published_by' => $row->revisionPublisher ? ['id' => $row->revisionPublisher->id, 'name' => $row->revisionPublisher->name] : null,
            'revision_published_at' => $row->revision_published_at?->toIso8601String(),
            'student' => $row->studentProfile ? [
                'id' => $row->studentProfile->id,
                'admission_number' => $row->studentProfile->admission_number,
                'full_name' => trim(($row->studentProfile->first_name ?? '').' '.($row->studentProfile->last_name ?? '')),
                'program' => $row->studentProfile->program ? [
                    'id' => $row->studentProfile->program->id,
                    'code' => $row->studentProfile->program->code,
                    'name' => $row->studentProfile->program->name,
                ] : null,
            ] : null,
            'unit' => $row->unit ? [
                'id' => $row->unit->id,
                'code' => $row->unit->code,
                'name' => $row->unit->name,
                'credit_hours' => (float) $row->unit->credit_hours,
            ] : null,
            'semester' => $row->semester ? [
                'id' => $row->semester->id,
                'name' => $row->semester->name,
                'academic_year' => $row->semester->academicYear?->name,
            ] : null,
            'exam_period' => $row->examPeriod ? [
                'id' => $row->examPeriod->id,
                'code' => $row->examPeriod->code,
                'name' => $row->examPeriod->name,
                'status' => $row->examPeriod->status,
            ] : null,
            'exam_paper' => ($row->examPaper && $paperVisibleToStudent) ? [
                'id' => $row->examPaper->id,
                'reference_number' => $row->examPaper->reference_number,
                'title' => $row->examPaper->title,
                'exam_type' => $row->examPaper->exam_type,
                'exam_date' => $row->examPaper->exam_date?->format('Y-m-d'),
                'start_time' => $row->examPaper->start_time ? substr((string) $row->examPaper->start_time, 0, 5) : null,
                'end_time' => $row->examPaper->end_time ? substr((string) $row->examPaper->end_time, 0, 5) : null,
                'venue' => $row->examPaper->venue ?: $row->examPaper->room?->name,
                'max_score' => (string) $row->examPaper->max_score,
                'weight' => (string) $row->examPaper->weight,
                'status' => $row->examPaper->statusEnum()->value,
            ] : null,
            'finance' => $this->resolveTrustedFinanceStatus($row, $feePolicy),
            'attempt_history' => $maskUnpublishedForStudent
                ? array_values(array_filter($attemptHistory, fn ($h) => ! empty($h['was_published'])))
                : $attemptHistory,
        ];
    }

    /**
     * Derive payment status strictly from trusted Finance Invoice records (zero frontend payment input).
     *
     * @param  array<string, mixed>|null  $feePolicy
     * @return array<string, mixed>
     */
    public function resolveTrustedFinanceStatus(SupplementarySpecialExam $row, ?array $feePolicy = null): array
    {
        $feePolicy ??= $this->getFeePolicySettings();
        $configuredStructureId = match ($row->exam_type) {
            'supplementary' => $feePolicy['supplementary_fee_structure_id'] ?? null,
            'special' => $feePolicy['special_fee_structure_id'] ?? null,
            'retake' => $feePolicy['retake_fee_structure_id'] ?? null,
            default => null,
        };
        $clearanceRequired = (bool) ($feePolicy['require_fee_clearance'] ?? false);

        $inv = $row->relationLoaded('invoice') ? $row->invoice : ($row->invoice_id ? Invoice::find($row->invoice_id) : null);

        if ($inv && $inv->canonicalStatus() !== InvoiceStatus::CANCELLED) {
            $canonical = $inv->canonicalStatus();
            $balance = Money::fromDecimalString($inv->balance ?? '0.00');
            $isPaid = $canonical === InvoiceStatus::PAID || ! Money::isPositive($balance);

            $paymentStatus = match (true) {
                $isPaid => 'paid',
                $canonical === InvoiceStatus::PARTIALLY_PAID => 'partially_paid',
                $canonical === InvoiceStatus::DRAFT => 'draft_invoice',
                default => 'unpaid',
            };

            return [
                'payment_status' => $paymentStatus,
                'clearance_required' => $clearanceRequired,
                'is_cleared' => ! $clearanceRequired || $isPaid,
                'configured_fee_structure_id' => $configuredStructureId,
                'invoice' => [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'amount' => (string) $inv->amount,
                    'amount_paid' => (string) $inv->amount_paid,
                    'balance' => (string) $inv->balance,
                    'currency' => $inv->currency ?: ($feePolicy['currency'] ?? 'KES'),
                    'status' => $canonical->value,
                ],
            ];
        }

        if ($configuredStructureId !== null) {
            return [
                'payment_status' => 'pending_invoice',
                'clearance_required' => $clearanceRequired,
                'is_cleared' => ! $clearanceRequired,
                'configured_fee_structure_id' => $configuredStructureId,
                'invoice' => null,
            ];
        }

        return [
            'payment_status' => 'not_configured',
            'clearance_required' => $clearanceRequired,
            'is_cleared' => true,
            'configured_fee_structure_id' => null,
            'invoice' => null,
        ];
    }

    /**
     * Register one or multiple eligible students for Supplementary or Retake examinations.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function registerSupplementaryOrRetake(array $data, User $actor): array
    {
        $examType = (string) ($data['exam_type'] ?? 'supplementary');
        if (! in_array($examType, ['supplementary', 'retake'], true)) {
            throw ValidationException::withMessages([
                'exam_type' => 'Exam type must be supplementary or retake.',
            ]);
        }

        $resultIds = [];
        if (! empty($data['student_unit_result_id'])) {
            $resultIds[] = (int) $data['student_unit_result_id'];
        }
        if (! empty($data['student_unit_result_ids']) && is_array($data['student_unit_result_ids'])) {
            foreach ($data['student_unit_result_ids'] as $id) {
                $resultIds[] = (int) $id;
            }
        }
        $resultIds = array_values(array_unique(array_filter($resultIds)));

        if ($resultIds === []) {
            throw ValidationException::withMessages([
                'student_unit_result_ids' => 'Select at least one eligible student unit result.',
            ]);
        }

        $autoApprove = array_key_exists('auto_approve', $data)
            ? filter_var($data['auto_approve'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $notes = ! empty($data['notes']) ? mb_substr(trim((string) $data['notes']), 0, 500) : null;

        $createdRecords = DB::transaction(function () use ($resultIds, $examType, $data, $actor, $autoApprove, $notes) {
            $period = null;
            $paper = null;

            if (! empty($data['exam_paper_id'])) {
                $paper = ExamPaper::with('examPeriod')->whereKey((int) $data['exam_paper_id'])->lockForUpdate()->first();
                if (! $paper || $paper->statusEnum() === ExamPaperStatus::CANCELLED) {
                    throw ValidationException::withMessages([
                        'exam_paper_id' => 'Selected examination paper is invalid or cancelled.',
                    ]);
                }
                if ($paper->typeEnum()->value !== $examType) {
                    throw ValidationException::withMessages([
                        'exam_paper_id' => "Selected examination paper type ({$paper->exam_type}) does not match {$examType}.",
                    ]);
                }
                $period = $paper->examPeriod;
            } elseif (! empty($data['exam_period_id'])) {
                $period = ExamPeriod::whereKey((int) $data['exam_period_id'])->lockForUpdate()->first();
                if (! $period || $period->status === 'cancelled') {
                    throw ValidationException::withMessages([
                        'exam_period_id' => 'Selected examination period is invalid or cancelled.',
                    ]);
                }
            }

            $created = [];
            foreach ($resultIds as $resId) {
                $unitResult = StudentUnitResult::with(['studentProfile', 'unit', 'semester'])
                    ->whereKey($resId)
                    ->lockForUpdate()
                    ->first();

                if (! $unitResult || ! $unitResult->studentProfile) {
                    throw ValidationException::withMessages([
                        'student_unit_result_ids' => "Student unit result #{$resId} was not found.",
                    ]);
                }

                if ($paper && (int) $paper->unit_id !== (int) $unitResult->unit_id) {
                    throw ValidationException::withMessages([
                        'exam_paper_id' => "Selected paper unit does not match unit {$unitResult->unit?->code}.",
                    ]);
                }

                $existingAttempts = SupplementarySpecialExam::query()
                    ->where('student_unit_result_id', $unitResult->id)
                    ->lockForUpdate()
                    ->get();

                $eval = $this->evaluateResultEligibility($unitResult, $existingAttempts);

                if ($unitResult->result_status === 'pass') {
                    throw ValidationException::withMessages([
                        'eligibility' => "Student {$unitResult->studentProfile->admission_number} has already passed {$unitResult->unit?->code} and cannot be registered for {$examType}.",
                    ]);
                }
                if ($unitResult->result_status === 'withheld') {
                    throw ValidationException::withMessages([
                        'eligibility' => "Withheld irregularity result for {$unitResult->studentProfile->admission_number} cannot be registered for {$examType}.",
                    ]);
                }
                if ($unitResult->result_status === 'incomplete') {
                    throw ValidationException::withMessages([
                        'eligibility' => "Incomplete result for {$unitResult->studentProfile->admission_number} cannot be registered until missing marks are resolved.",
                    ]);
                }
                if ($unitResult->result_status === 'absent') {
                    throw ValidationException::withMessages([
                        'eligibility' => "Absent primary sitting for {$unitResult->studentProfile->admission_number} must use the Special Examination workflow.",
                    ]);
                }
                if ($eval['category'] === 'ineligible_unapproved') {
                    throw ValidationException::withMessages([
                        'eligibility' => $eval['reason'],
                    ]);
                }
                if ($eval['category'] === 'already_registered') {
                    throw ValidationException::withMessages([
                        'duplicate' => $eval['reason'],
                    ]);
                }

                if ($examType === 'supplementary' && $eval['category'] === 'retake_eligible') {
                    throw ValidationException::withMessages([
                        'exam_type' => "Student {$unitResult->studentProfile->admission_number} has already exhausted their 1st Supplementary attempt in {$unitResult->unit?->code}; register a Retake instead.",
                    ]);
                }

                // Resolve scheme grade cap: Supplementary defaults to scheme->supplementary_max_grade ('C'); Retake defaults to scheme->retake_max_grade (null = uncapped)
                $scheme = $this->consolidationService->resolveGradingScheme(
                    $unitResult->studentProfile->program_id ? (int) $unitResult->studentProfile->program_id : null,
                    $unitResult->grading_scheme_id ? (int) $unitResult->grading_scheme_id : null
                );

                $cappedGrade = $examType === 'supplementary'
                    ? ($scheme->supplementary_max_grade ?: 'C')
                    : ($scheme->retake_max_grade ?: null);

                $nonRejectedCount = $existingAttempts->where('approval_status', '!=', 'rejected')->count();
                $attemptNumber = $examType === 'retake'
                    ? max(2, $nonRejectedCount + 1)
                    : ($nonRejectedCount + 1);

                if ($paper && $paper->exam_date && $paper->start_time && $paper->end_time) {
                    $this->assertNoCandidateTimeClash($unitResult->student_profile_id, $paper);
                }

                $now = now();
                $approvalStatus = $autoApprove ? 'approved' : 'pending';

                $record = SupplementarySpecialExam::create([
                    'student_unit_result_id' => $unitResult->id,
                    'student_profile_id' => $unitResult->student_profile_id,
                    'unit_id' => $unitResult->unit_id,
                    'semester_id' => $unitResult->semester_id,
                    'exam_period_id' => $period?->id,
                    'exam_paper_id' => $paper?->id,
                    'exam_type' => $examType,
                    'attempt_number' => $attemptNumber,
                    'previous_score' => $unitResult->total_score,
                    'previous_coursework_score' => $unitResult->coursework_score,
                    'previous_exam_score' => $unitResult->exam_score,
                    'previous_grade' => $unitResult->grade,
                    'previous_grade_point' => $unitResult->grade_point,
                    'previous_result_status' => $unitResult->result_status,
                    'capped_grade' => $cappedGrade,
                    'approval_status' => $approvalStatus,
                    'revision_status' => 'pending_sitting',
                    'request_reason' => $notes ?: ucfirst($examType).' examination registration',
                    'requested_by' => $actor->id,
                    'requested_at' => $now,
                    'reviewed_by' => $autoApprove ? $actor->id : null,
                    'reviewed_at' => $autoApprove ? $now : null,
                    'review_notes' => $autoApprove ? ($notes ?: 'Approved upon academic eligibility verification') : null,
                ]);

                $this->auditService->log(
                    "{$examType}_exam_registered",
                    $record,
                    null,
                    [
                        'student_profile_id' => $record->student_profile_id,
                        'unit_id' => $record->unit_id,
                        'exam_type' => $examType,
                        'attempt_number' => $attemptNumber,
                        'capped_grade' => $cappedGrade,
                        'approval_status' => $approvalStatus,
                    ],
                    sprintf(
                        'Registered %s (%s) for %s examination attempt #%d in %s (%s)',
                        $unitResult->studentProfile->admission_number,
                        trim($unitResult->studentProfile->first_name.' '.$unitResult->studentProfile->last_name),
                        $examType,
                        $attemptNumber,
                        $unitResult->unit?->code ?? "Unit #{$unitResult->unit_id}",
                        $approvalStatus
                    )
                );

                $created[] = $record;
            }

            return $created;
        });

        foreach ($createdRecords as $rec) {
            if ($rec->approval_status === 'approved') {
                $this->notifyStudentAttemptStatus(
                    $rec,
                    ucfirst($rec->exam_type).' Examination Approved',
                    sprintf(
                        'You have been approved to sit the %s examination (Attempt #%d) for %s.',
                        $rec->exam_type,
                        $rec->attempt_number,
                        $rec->unit?->code ?? 'your registered unit'
                    )
                );
            }
        }

        return [
            'registered_count' => count($createdRecords),
            'records' => array_map(fn (SupplementarySpecialExam $r) => $this->formatAttemptRecord($r->fresh([
                'studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer',
            ])), $createdRecords),
        ];
    }

    /**
     * Initiate a Special Examination request (by owning student or authorized staff) with mandatory justification reason.
     *
     * @param  array<string, mixed>  $data
     */
    public function requestSpecialExam(array $data, User $actor, bool $isStudentInitiator = false): array
    {
        $cleanReason = trim((string) ($data['reason'] ?? ''));
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A mandatory reason of at least 5 characters is required for a Special Examination request.',
            ]);
        }
        $cleanReason = mb_substr($cleanReason, 0, 1000);

        $record = DB::transaction(function () use ($data, $actor, $isStudentInitiator, $cleanReason) {
            $unitResult = StudentUnitResult::with(['studentProfile', 'unit', 'semester'])
                ->whereKey((int) ($data['student_unit_result_id'] ?? 0))
                ->lockForUpdate()
                ->first();

            if (! $unitResult || ! $unitResult->studentProfile) {
                throw ValidationException::withMessages([
                    'student_unit_result_id' => 'Selected unit result record was not found.',
                ]);
            }

            if ($isStudentInitiator) {
                $ownProfile = $actor->studentProfile;
                if (! $ownProfile || (int) $unitResult->student_profile_id !== (int) $ownProfile->id) {
                    abort(403, 'You can only request a Special Examination for your own academic records.');
                }
                if (! $unitResult->is_published) {
                    throw ValidationException::withMessages([
                        'student_unit_result_id' => 'Special Examination requests can only be submitted on published absent examination records.',
                    ]);
                }
            } elseif (! $unitResult->is_published && $unitResult->approval_status !== ResultApprovalStatus::APPROVED->value) {
                throw ValidationException::withMessages([
                    'student_unit_result_id' => 'Primary sitting result must be approved or published before initiating a Special Examination request.',
                ]);
            }

            if ($unitResult->result_status === 'pass') {
                throw ValidationException::withMessages([
                    'eligibility' => 'Passed students cannot request a Special Examination.',
                ]);
            }
            if ($unitResult->result_status === 'withheld') {
                throw ValidationException::withMessages([
                    'eligibility' => 'Withheld irregularity results are ineligible for Special Examinations.',
                ]);
            }
            if ($unitResult->result_status !== 'absent') {
                throw ValidationException::withMessages([
                    'eligibility' => 'Special Examinations are reserved for excused absent primary sittings. Failed results must use Supplementary or Retake registration.',
                ]);
            }

            $existingAttempts = SupplementarySpecialExam::query()
                ->where('student_unit_result_id', $unitResult->id)
                ->lockForUpdate()
                ->get();

            $eval = $this->evaluateResultEligibility($unitResult, $existingAttempts);
            if ($eval['category'] === 'already_registered') {
                throw ValidationException::withMessages([
                    'duplicate' => 'An active Special Examination request or approved sitting already exists for this unit.',
                ]);
            }

            $periodId = null;
            if (! $isStudentInitiator && ! empty($data['exam_period_id'])) {
                $period = ExamPeriod::whereKey((int) $data['exam_period_id'])->first();
                if (! $period || $period->status === 'cancelled') {
                    throw ValidationException::withMessages([
                        'exam_period_id' => 'Selected examination period is invalid or cancelled.',
                    ]);
                }
                $periodId = $period->id;
            }

            $nonRejectedCount = $existingAttempts->where('approval_status', '!=', 'rejected')->count();

            $attempt = SupplementarySpecialExam::create([
                'student_unit_result_id' => $unitResult->id,
                'student_profile_id' => $unitResult->student_profile_id,
                'unit_id' => $unitResult->unit_id,
                'semester_id' => $unitResult->semester_id,
                'exam_period_id' => $periodId,
                'exam_paper_id' => null,
                'exam_type' => 'special',
                'attempt_number' => $nonRejectedCount + 1,
                'previous_score' => $unitResult->total_score,
                'previous_coursework_score' => $unitResult->coursework_score,
                'previous_exam_score' => $unitResult->exam_score,
                'previous_grade' => $unitResult->grade,
                'previous_grade_point' => $unitResult->grade_point,
                'previous_result_status' => $unitResult->result_status,
                'capped_grade' => null, // Special examinations are uncapped per confirmed policy A1
                'approval_status' => 'pending',
                'revision_status' => 'pending_sitting',
                'request_reason' => $cleanReason,
                'requested_by' => $actor->id,
                'requested_at' => now(),
            ]);

            $this->auditService->log(
                'special_exam_requested',
                $attempt,
                null,
                [
                    'student_profile_id' => $attempt->student_profile_id,
                    'unit_id' => $attempt->unit_id,
                    'reason' => $cleanReason,
                    'initiated_by_student' => $isStudentInitiator,
                ],
                sprintf(
                    'Special Examination requested for %s in %s: %s',
                    $unitResult->studentProfile->admission_number,
                    $unitResult->unit?->code ?? "Unit #{$unitResult->unit_id}",
                    $cleanReason
                )
            );

            return $attempt;
        });

        return $this->formatAttemptRecord(
            $record->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester']),
            $isStudentInitiator
        );
    }

    /**
     * Review and approve or reject a pending Supplementary, Special, or Retake examination record.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function decideAttempt(SupplementarySpecialExam $attempt, string $decision, User $actor, array $data = []): array
    {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages([
                'decision' => 'Decision must be approved or rejected.',
            ]);
        }

        if ($decision === 'rejected') {
            $reason = trim((string) ($data['reason'] ?? ''));
            if (mb_strlen($reason) < 5) {
                throw ValidationException::withMessages([
                    'reason' => 'A rejection reason of at least 5 characters is required.',
                ]);
            }
        }

        $updated = DB::transaction(function () use ($attempt, $decision, $actor, $data) {
            $locked = SupplementarySpecialExam::with(['studentProfile', 'unit', 'result'])
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'pending') {
                throw ValidationException::withMessages([
                    'approval_status' => "Only pending requests can be reviewed (current status: {$locked->approval_status}).",
                ]);
            }

            $oldStatus = $locked->approval_status;
            $now = now();

            if ($decision === 'rejected') {
                $cleanReason = mb_substr(trim((string) $data['reason']), 0, 500);
                $locked->update([
                    'approval_status' => 'rejected',
                    'revision_status' => 'rejected',
                    'reviewed_by' => $actor->id,
                    'reviewed_at' => $now,
                    'rejection_reason' => $cleanReason,
                ]);

                $this->auditService->log(
                    'supplementary_special_rejected',
                    $locked,
                    ['approval_status' => $oldStatus],
                    ['approval_status' => 'rejected', 'rejection_reason' => $cleanReason],
                    sprintf('Rejected %s exam request #%d (%s): %s', $locked->exam_type, $locked->id, $locked->unit?->code ?? '', $cleanReason)
                );

                return $locked;
            }

            // decision === 'approved'
            $periodId = $locked->exam_period_id;
            $paperId = $locked->exam_paper_id;

            if (! empty($data['exam_paper_id'])) {
                $paper = ExamPaper::with('examPeriod')->whereKey((int) $data['exam_paper_id'])->lockForUpdate()->first();
                if (! $paper || $paper->statusEnum() === ExamPaperStatus::CANCELLED) {
                    throw ValidationException::withMessages(['exam_paper_id' => 'Selected examination paper is invalid or cancelled.']);
                }
                if ((int) $paper->unit_id !== (int) $locked->unit_id || $paper->typeEnum()->value !== $locked->exam_type) {
                    throw ValidationException::withMessages(['exam_paper_id' => 'Selected paper unit or exam type does not match this request.']);
                }
                if ($paper->exam_date && $paper->start_time && $paper->end_time) {
                    $this->assertNoCandidateTimeClash($locked->student_profile_id, $paper);
                }
                $paperId = $paper->id;
                $periodId = $paper->exam_period_id;
            } elseif (! empty($data['exam_period_id'])) {
                $period = ExamPeriod::whereKey((int) $data['exam_period_id'])->lockForUpdate()->first();
                if (! $period || $period->status === 'cancelled') {
                    throw ValidationException::withMessages(['exam_period_id' => 'Selected examination period is invalid or cancelled.']);
                }
                $periodId = $period->id;
            }

            $notes = ! empty($data['notes']) ? mb_substr(trim((string) $data['notes']), 0, 500) : null;

            $locked->update([
                'approval_status' => 'approved',
                'exam_period_id' => $periodId,
                'exam_paper_id' => $paperId,
                'reviewed_by' => $actor->id,
                'reviewed_at' => $now,
                'review_notes' => $notes,
                'rejection_reason' => null,
            ]);

            $this->auditService->log(
                'supplementary_special_approved',
                $locked,
                ['approval_status' => $oldStatus],
                [
                    'approval_status' => 'approved',
                    'exam_period_id' => $periodId,
                    'exam_paper_id' => $paperId,
                    'review_notes' => $notes,
                ],
                sprintf('Approved %s exam request #%d for %s in %s', $locked->exam_type, $locked->id, $locked->studentProfile?->admission_number ?? '', $locked->unit?->code ?? '')
            );

            return $locked;
        });

        $unitCode = $updated->unit?->code ?? 'your academic unit';
        if ($updated->approval_status === 'approved') {
            $this->notifyStudentAttemptStatus(
                $updated,
                ucfirst($updated->exam_type).' Examination Request Approved',
                "Your {$updated->exam_type} examination request for {$unitCode} has been approved.",
                'success'
            );
        } else {
            $this->notifyStudentAttemptStatus(
                $updated,
                ucfirst($updated->exam_type).' Examination Request Rejected',
                "Your {$updated->exam_type} examination request for {$unitCode} was not approved: {$updated->rejection_reason}",
                'warning'
            );
        }

        return $this->formatAttemptRecord(
            $updated->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer'])
        );
    }

    /**
     * Link an approved attempt to an existing ExamPaper or schedule a new Supplementary/Special/Retake ExamPaper
     * reusing ExaminationService room, invigilator, duplicate, and student time-clash validation.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function scheduleOrLinkPaper(array $data, User $actor): array
    {
        return DB::transaction(function () use ($data, $actor) {
            $attemptIds = [];
            if (! empty($data['attempt_id'])) {
                $attemptIds[] = (int) $data['attempt_id'];
            }
            if (! empty($data['attempt_ids']) && is_array($data['attempt_ids'])) {
                foreach ($data['attempt_ids'] as $id) {
                    $attemptIds[] = (int) $id;
                }
            }
            $attemptIds = array_values(array_unique(array_filter($attemptIds)));

            if ($attemptIds === []) {
                throw ValidationException::withMessages([
                    'attempt_ids' => 'Select at least one approved examination attempt to schedule.',
                ]);
            }

            $attempts = SupplementarySpecialExam::with(['studentProfile', 'unit'])
                ->whereIn('id', $attemptIds)
                ->lockForUpdate()
                ->get();

            if ($attempts->count() !== count($attemptIds)) {
                throw ValidationException::withMessages([
                    'attempt_ids' => 'One or more selected examination attempts could not be found.',
                ]);
            }

            foreach ($attempts as $a) {
                if ($a->approval_status !== 'approved') {
                    throw ValidationException::withMessages([
                        'approval_status' => "Attempt #{$a->id} must be approved before scheduling an examination sitting.",
                    ]);
                }
                if ($a->revision_status === 'published') {
                    throw ValidationException::withMessages([
                        'revision_status' => "Attempt #{$a->id} already has a published result revision and cannot be rescheduled.",
                    ]);
                }
            }

            $distinctUnits = $attempts->pluck('unit_id')->unique();
            $distinctTypes = $attempts->pluck('exam_type')->unique();
            if ($distinctUnits->count() > 1 || $distinctTypes->count() > 1) {
                throw ValidationException::withMessages([
                    'attempt_ids' => 'Batch paper scheduling requires attempts belonging to the same academic unit and examination type.',
                ]);
            }

            $unitId = (int) $distinctUnits->first();
            $examType = (string) $distinctTypes->first();

            if (! empty($data['exam_paper_id'])) {
                $paper = ExamPaper::with('examPeriod')->whereKey((int) $data['exam_paper_id'])->lockForUpdate()->first();
                if (! $paper || $paper->statusEnum() === ExamPaperStatus::CANCELLED) {
                    throw ValidationException::withMessages([
                        'exam_paper_id' => 'Selected examination paper is invalid or cancelled.',
                    ]);
                }
                if ((int) $paper->unit_id !== $unitId || $paper->typeEnum()->value !== $examType) {
                    throw ValidationException::withMessages([
                        'exam_paper_id' => "Selected paper must match unit ID {$unitId} and exam type '{$examType}'.",
                    ]);
                }
            } else {
                // Pre-assign exam_period_id onto attempts so ExaminationService::resolveAffectedStudentIds()
                // includes these candidates during creation conflict checks!
                $periodId = (int) ($data['exam_period_id'] ?? 0);
                if ($periodId <= 0) {
                    throw ValidationException::withMessages([
                        'exam_period_id' => 'An examination period is required to schedule a new examination paper.',
                    ]);
                }

                foreach ($attempts as $a) {
                    $a->update(['exam_period_id' => $periodId]);
                }

                $paper = $this->examinationService->createExamPaper([
                    'exam_period_id' => $periodId,
                    'unit_id' => $unitId,
                    'program_id' => $data['program_id'] ?? $attempts->first()->studentProfile?->program_id,
                    'class_group_id' => $data['class_group_id'] ?? null,
                    'exam_type' => $examType,
                    'title' => $data['title'] ?? null,
                    'exam_date' => $data['exam_date'] ?? null,
                    'start_time' => $data['start_time'] ?? null,
                    'end_time' => $data['end_time'] ?? null,
                    'duration_minutes' => $data['duration_minutes'] ?? null,
                    'room_id' => $data['room_id'] ?? null,
                    'venue' => $data['venue'] ?? null,
                    'invigilator_id' => $data['invigilator_id'] ?? null,
                    'max_score' => $data['max_score'] ?? 70,
                    'weight' => $data['weight'] ?? 70,
                    'instructions' => $data['instructions'] ?? null,
                    'status' => $data['status'] ?? ExamPaperStatus::SCHEDULED->value,
                ], $actor->id);
            }

            if ($paper->exam_date && $paper->start_time && $paper->end_time) {
                foreach ($attempts as $a) {
                    $this->assertNoCandidateTimeClash($a->student_profile_id, $paper);
                }
            }

            foreach ($attempts as $a) {
                $a->update([
                    'exam_period_id' => $paper->exam_period_id,
                    'exam_paper_id' => $paper->id,
                ]);
            }

            $this->auditService->log(
                'supplementary_paper_scheduled',
                $paper,
                null,
                [
                    'exam_paper_id' => $paper->id,
                    'reference_number' => $paper->reference_number,
                    'exam_type' => $examType,
                    'attempt_ids' => $attemptIds,
                ],
                sprintf('Linked %d %s candidate attempt(s) to ExamPaper %s', count($attemptIds), $examType, $paper->reference_number)
            );

            return [
                'exam_paper' => $paper->fresh($this->examinationService->paperDetailRelations()),
                'linked_count' => $attempts->count(),
            ];
        });
    }

    /**
     * Assert that a specific candidate does not already have an overlapping scheduled examination paper.
     */
    protected function assertNoCandidateTimeClash(int $studentProfileId, ExamPaper $targetPaper): void
    {
        $examDate = $targetPaper->exam_date?->format('Y-m-d');
        $startTime = $targetPaper->start_time;
        $endTime = $targetPaper->end_time;
        if (! $examDate || ! $startTime || ! $endTime) {
            return;
        }

        $overlapping = ExamPaper::with(['examPeriod', 'unit:id,code,name'])
            ->where('id', '!=', $targetPaper->id)
            ->whereDate('exam_date', $examDate)
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->get();

        foreach ($overlapping as $other) {
            $eligibleIds = $this->examinationService->getEligibleStudents($other)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (in_array($studentProfileId, $eligibleIds, true)) {
                $otherStart = substr((string) $other->start_time, 0, 5);
                $otherEnd = substr((string) $other->end_time, 0, 5);
                $otherCode = $other->unit?->code ?? "Unit #{$other->unit_id}";
                throw ValidationException::withMessages([
                    'start_time' => "Student schedule conflict: candidate is already scheduled for {$other->reference_number} ({$otherCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                ]);
            }
        }
    }

    /**
     * Issue or link an Examination Fee Invoice using StudentInvoiceService (never trusting frontend payment status).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function attachOrGenerateFeeInvoice(SupplementarySpecialExam $attempt, array $data, User $actor): array
    {
        $updated = DB::transaction(function () use ($attempt, $data, $actor) {
            $locked = SupplementarySpecialExam::with(['studentProfile', 'unit', 'semester.academicYear', 'examPeriod', 'invoice'])
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'approved') {
                throw ValidationException::withMessages([
                    'approval_status' => 'Only approved examination attempts can be billed or linked to an invoice.',
                ]);
            }

            if ($locked->invoice && $locked->invoice->canonicalStatus() !== InvoiceStatus::CANCELLED) {
                throw ValidationException::withMessages([
                    'invoice_id' => "Attempt #{$locked->id} is already linked to active invoice {$locked->invoice->invoice_number}.",
                ]);
            }

            // Branch A: Link an existing trusted Invoice belonging to this student
            if (! empty($data['invoice_id'])) {
                $existingInv = Invoice::whereKey((int) $data['invoice_id'])->lockForUpdate()->first();
                if (! $existingInv || (int) $existingInv->student_profile_id !== (int) $locked->student_profile_id) {
                    throw ValidationException::withMessages([
                        'invoice_id' => 'Selected invoice does not belong to this student.',
                    ]);
                }
                if ($existingInv->canonicalStatus() === InvoiceStatus::CANCELLED) {
                    throw ValidationException::withMessages([
                        'invoice_id' => 'Cannot link a cancelled invoice.',
                    ]);
                }

                $locked->update(['invoice_id' => $existingInv->id]);

                $this->auditService->log(
                    'supplementary_invoice_linked',
                    $locked,
                    ['invoice_id' => null],
                    ['invoice_id' => $existingInv->id, 'invoice_number' => $existingInv->invoice_number],
                    "Linked existing invoice {$existingInv->invoice_number} to {$locked->exam_type} attempt #{$locked->id}"
                );

                return $locked;
            }

            // Branch B: Generate a new Invoice from an active FeeType::EXAM FeeStructure via StudentInvoiceService
            $feePolicy = $this->getFeePolicySettings();
            $defaultStructureId = match ($locked->exam_type) {
                'supplementary' => $feePolicy['supplementary_fee_structure_id'],
                'special' => $feePolicy['special_fee_structure_id'],
                'retake' => $feePolicy['retake_fee_structure_id'],
                default => null,
            };

            $feeStructureId = ! empty($data['fee_structure_id']) ? (int) $data['fee_structure_id'] : $defaultStructureId;
            if (! $feeStructureId) {
                throw ValidationException::withMessages([
                    'fee_structure_id' => 'No examination fee structure is configured or selected. Select an active Examination Fee Structure or configure one in Settings.',
                ]);
            }

            $structure = FeeStructure::whereKey($feeStructureId)->first();
            if (! $structure || ! $structure->is_active) {
                throw ValidationException::withMessages([
                    'fee_structure_id' => 'Selected examination fee structure is inactive or unavailable.',
                ]);
            }

            $feeTypeVal = $structure->type instanceof FeeType ? $structure->type->value : (string) $structure->type;
            if ($feeTypeVal !== FeeType::EXAM->value) {
                throw ValidationException::withMessages([
                    'fee_structure_id' => 'Only Fee Structures of type Examination Fees (exam) can be billed for supplementary/special/retake attempts.',
                ]);
            }

            $this->accountService->ensureAccountForStudent($locked->student_profile_id, $actor);

            $targetSemId = $locked->examPeriod?->semester_id ?? $locked->semester_id;
            $targetAyId = $locked->examPeriod?->academic_year_id ?? $locked->semester?->academic_year_id;

            $alreadyLockedInPeriod = InvoiceFeeLock::query()
                ->where('student_profile_id', $locked->student_profile_id)
                ->where('fee_structure_id', $structure->id)
                ->where('academic_year_id', $targetAyId)
                ->exists();

            $unitCode = $locked->unit?->code ?? "Unit #{$locked->unit_id}";
            $desc = sprintf('%s (%s — Attempt #%d)', $structure->name, $unitCode, $locked->attempt_number);

            $invoice = $this->invoiceService->generateInvoice([
                'student_profile_id' => $locked->student_profile_id,
                'program_id' => $locked->studentProfile?->program_id,
                'academic_year_id' => $targetAyId,
                'semester_id' => $targetSemId,
                'fee_structure_ids' => [$structure->id],
                'include_optional' => true,
                'is_additional_charge' => $alreadyLockedInPeriod,
                'adjustment_reason' => $alreadyLockedInPeriod
                    ? "Additional {$locked->exam_type} examination sitting charge for {$unitCode} (Attempt #{$locked->attempt_number})"
                    : null,
                'description' => $desc,
            ], $actor);

            $locked->update(['invoice_id' => $invoice->id]);

            $this->auditService->log(
                'supplementary_invoice_generated',
                $locked,
                ['invoice_id' => null],
                ['invoice_id' => $invoice->id, 'invoice_number' => $invoice->invoice_number, 'amount' => (string) $invoice->amount],
                "Generated examination fee invoice {$invoice->invoice_number} for {$locked->exam_type} attempt #{$locked->id}"
            );

            return $locked;
        });

        return $this->formatAttemptRecord(
            $updated->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer'])
        );
    }

    /**
     * Stage 8.6 Phase 3: Calculate staged draft result revision from locked remedial ExamMark + locked primary coursework.
     * NEVER mutates the student's existing published StudentUnitResult during draft calculation.
     *
     * @return array<string, mixed>
     */
    public function calculateStagedRevision(SupplementarySpecialExam $attempt, User $actor, ?int $gradingSchemeId = null): array
    {
        $calculated = DB::transaction(function () use ($attempt, $actor, $gradingSchemeId) {
            $locked = SupplementarySpecialExam::with(['studentProfile', 'unit', 'result', 'examPaper.examPeriod'])
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'approved') {
                throw ValidationException::withMessages([
                    'approval_status' => 'Only approved examination attempts can have result revisions calculated.',
                ]);
            }

            if ($locked->revision_status === 'published') {
                throw ValidationException::withMessages([
                    'revision_status' => 'This examination attempt result revision has already been published and cannot be recalculated.',
                ]);
            }

            $unitResult = StudentUnitResult::whereKey($locked->student_unit_result_id)->lockForUpdate()->firstOrFail();

            // Resolve remedial ExamPaper
            $paper = $locked->examPaper;
            if (! $paper && $locked->exam_period_id) {
                $paper = ExamPaper::query()
                    ->where('exam_period_id', $locked->exam_period_id)
                    ->where('unit_id', $locked->unit_id)
                    ->where('exam_type', $locked->exam_type)
                    ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
                    ->first();
            }

            if (! $paper) {
                throw ValidationException::withMessages([
                    'exam_paper_id' => 'No scheduled supplementary/special/retake examination paper is linked to this attempt.',
                ]);
            }

            $paper = ExamPaper::whereKey($paper->id)->lockForUpdate()->firstOrFail();
            if ($paper->statusEnum() !== ExamPaperStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'exam_paper' => "Examination paper '{$paper->reference_number}' must have locked marks before calculating result revisions.",
                ]);
            }

            $mark = ExamMark::query()
                ->where('exam_paper_id', $paper->id)
                ->where('student_profile_id', $locked->student_profile_id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->first();

            if (! $mark) {
                throw ValidationException::withMessages([
                    'exam_marks' => "No examination mark has been entered for {$locked->studentProfile?->admission_number} on {$paper->reference_number}.",
                ]);
            }

            if ($mark->statusEnum() !== ExamMarkStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'exam_marks' => "Examination mark for {$locked->studentProfile?->admission_number} on {$paper->reference_number} must be locked first.",
                ]);
            }

            $scheme = $this->consolidationService->resolveGradingScheme(
                $locked->studentProfile?->program_id ? (int) $locked->studentProfile->program_id : null,
                $gradingSchemeId ?? ($unitResult->grading_scheme_id ? (int) $unitResult->grading_scheme_id : null)
            );
            $scheme->loadMissing('rules');

            if ($scheme->rules->isEmpty()) {
                throw ValidationException::withMessages([
                    'grading_scheme_id' => "Grading scheme '{$scheme->name}' has no grade band rules configured.",
                ]);
            }

            // Carry forward locked primary coursework score & validate 100% component weighting
            $primaryCourseworkWeight = (float) ($unitResult->calculation_metadata['coursework_weight'] ?? 30.0);
            $paperWeight = round((float) $paper->weight, 2);
            $totalWeight = round($primaryCourseworkWeight + $paperWeight, 2);

            if ($totalWeight <= 0 || abs($totalWeight - 100.0) > 0.01) {
                throw ValidationException::withMessages([
                    'weights' => sprintf(
                        'Carried-forward coursework weight (%.2f%%) + %s exam paper weight (%.2f%%) = %.2f%% (must equal 100.00%%).',
                        $primaryCourseworkWeight,
                        $locked->exam_type,
                        $paperWeight,
                        $totalWeight
                    ),
                ]);
            }

            $decimals = max(0, min(2, (int) ($scheme->rounding_decimals ?? 2)));
            $courseworkScore = round((float) $unitResult->coursework_score, $decimals, PHP_ROUND_HALF_UP);
            $newExamScore = 0.0;
            $examPercentage = null;
            $rawTotalScore = $courseworkScore;
            $newGrade = null;
            $newGradePoint = 0.0;
            $newResultStatus = 'fail';
            $capApplied = false;
            $effectiveCapGrade = match ($locked->exam_type) {
                'supplementary' => $locked->capped_grade ?: ($scheme->supplementary_max_grade ?: null),
                'retake' => $locked->capped_grade ?: ($scheme->retake_max_grade ?: null),
                'special' => null,
                default => $locked->capped_grade,
            };

            if ($mark->irregularity_reported) {
                $newResultStatus = 'withheld';
                $newGrade = 'WH';
                $remarks = "Result withheld pending examination irregularity review on {$paper->reference_number}.";
            } elseif ($mark->is_absent) {
                if ($locked->exam_type === 'special') {
                    $newResultStatus = 'absent';
                    $newGrade = 'INC';
                    $remarks = "Candidate absent from Special Examination ({$paper->reference_number}).";
                } else {
                    $newResultStatus = 'fail';
                    $failRule = $scheme->rules->where('is_passing', false)->sortBy('min_score')->first();
                    $newGrade = $failRule?->grade ?? 'F';
                    $newGradePoint = $failRule ? (float) $failRule->grade_point : 0.0;
                    $remarks = sprintf('Absent from %s examination (%s) — recorded as Fail.', $locked->exam_type, $paper->reference_number);
                }
            } else {
                $maxScore = (float) $paper->max_score;
                $examPercentage = $maxScore > 0
                    ? round(((float) $mark->score / $maxScore) * 100.0, 2, PHP_ROUND_HALF_UP)
                    : 0.0;
                $examContributionRaw = ($examPercentage * $paperWeight) / 100.0;
                $newExamScore = round($examContributionRaw, $decimals, PHP_ROUND_HALF_UP);
                $rawTotalScore = round($courseworkScore + $newExamScore, $decimals, PHP_ROUND_HALF_UP);

                /** @var GradingSchemeRule|null $matchedRule */
                $matchedRule = $scheme->rules->first(function (GradingSchemeRule $r) use ($rawTotalScore) {
                    return $rawTotalScore >= ((float) $r->min_score - 0.0001)
                        && $rawTotalScore <= ((float) $r->max_score + 0.0001);
                });

                if (! $matchedRule) {
                    throw ValidationException::withMessages([
                        'grading_scheme' => sprintf("Calculated score %.2f falls outside defined ranges in '%s'.", $rawTotalScore, $scheme->name),
                    ]);
                }

                $minExamPct = $scheme->min_exam_pass_percentage !== null ? (float) $scheme->min_exam_pass_percentage : 0.0;
                $failedExamHurdle = $minExamPct > 0.0
                    && $paperWeight > 0
                    && ($examPercentage + 0.0001) < $minExamPct;

                if ($failedExamHurdle) {
                    $failRule = $scheme->rules->where('is_passing', false)->sortBy('min_score')->first();
                    $newGrade = $failRule?->grade ?? 'F';
                    $newGradePoint = $failRule ? (float) $failRule->grade_point : 0.0;
                    $newResultStatus = 'fail';
                    $remarks = sprintf(
                        'Failed minimum %s examination threshold (%.2f%% < %.2f%%).',
                        $locked->exam_type,
                        $examPercentage,
                        $minExamPct
                    );
                } else {
                    $newGrade = $matchedRule->grade;
                    $newGradePoint = (float) $matchedRule->grade_point;
                    $newResultStatus = $matchedRule->is_passing ? 'pass' : 'fail';
                    $remarks = ucfirst($locked->exam_type).' '.($matchedRule->classification ?: ($matchedRule->is_passing ? 'Pass' : 'Fail'));

                    // Apply configurable grade cap on passing Supplementary (or explicitly capped) attempts
                    if ($matchedRule->is_passing && $effectiveCapGrade !== null && trim($effectiveCapGrade) !== '') {
                        $capTarget = strtoupper(trim($effectiveCapGrade));
                        /** @var GradingSchemeRule|null $capRule */
                        $capRule = $scheme->rules->first(fn (GradingSchemeRule $r) => strtoupper($r->grade) === $capTarget);

                        if ($capRule && ((float) $matchedRule->grade_point > (float) $capRule->grade_point || (float) $rawTotalScore > (float) $capRule->max_score)) {
                            $newGrade = $capRule->grade;
                            $newGradePoint = (float) $capRule->grade_point;
                            $capApplied = true;
                            $remarks = sprintf(
                                '%s Pass (grade capped at %s from raw total %.2f%%)',
                                ucfirst($locked->exam_type),
                                $capRule->grade,
                                $rawTotalScore
                            );
                        }
                    }
                }
            }

            $locked->update([
                'exam_paper_id' => $paper->id,
                'exam_period_id' => $paper->exam_period_id,
                'capped_grade' => $effectiveCapGrade,
                'new_exam_score' => $newExamScore,
                'new_exam_percentage' => $examPercentage,
                'raw_total_score' => $rawTotalScore,
                'new_score' => $rawTotalScore,
                'new_grade' => $newGrade,
                'new_grade_point' => $newGradePoint,
                'new_result_status' => $newResultStatus,
                'revision_status' => 'draft_calculated',
                'calculated_by' => $actor->id,
                'calculated_at' => now(),
                'revision_approved_by' => null,
                'revision_approved_at' => null,
                'revision_approval_notes' => null,
                'calculation_metadata' => [
                    'grading_scheme_id' => $scheme->id,
                    'grading_scheme_name' => $scheme->name,
                    'exam_paper_id' => $paper->id,
                    'exam_paper_reference' => $paper->reference_number,
                    'exam_mark_id' => $mark->id,
                    'carried_coursework_score' => $courseworkScore,
                    'coursework_weight' => $primaryCourseworkWeight,
                    'exam_weight' => $paperWeight,
                    'min_exam_pass_percentage' => $scheme->min_exam_pass_percentage !== null ? (float) $scheme->min_exam_pass_percentage : null,
                    'cap_grade_configured' => $effectiveCapGrade,
                    'cap_applied' => $capApplied,
                    'remarks' => $remarks,
                ],
            ]);

            $this->auditService->log(
                'supplementary_revision_calculated',
                $locked,
                ['previous_score' => (string) $locked->previous_score, 'previous_grade' => $locked->previous_grade],
                [
                    'new_score' => $rawTotalScore,
                    'new_grade' => $newGrade,
                    'new_grade_point' => $newGradePoint,
                    'new_result_status' => $newResultStatus,
                    'cap_applied' => $capApplied,
                    'revision_status' => 'draft_calculated',
                ],
                sprintf(
                    'Calculated staged %s result revision #%d for %s in %s: %.2f%% (%s)',
                    $locked->exam_type,
                    $locked->id,
                    $locked->studentProfile?->admission_number ?? '',
                    $locked->unit?->code ?? '',
                    $rawTotalScore,
                    $newGrade ?? 'N/A'
                )
            );

            return $locked;
        });

        return $this->formatAttemptRecord(
            $calculated->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer', 'calculator'])
        );
    }

    /**
     * Batch-calculate staged draft revisions for all approved candidates on a locked remedial ExamPaper.
     *
     * @return array<string, mixed>
     */
    public function calculatePaperRevisions(ExamPaper $paper, User $actor, ?int $gradingSchemeId = null): array
    {
        if (! $paper->typeEnum()->isRemedial()) {
            throw ValidationException::withMessages([
                'exam_paper_id' => 'Only Supplementary, Special, or Retake examination papers use remedial revision calculation.',
            ]);
        }

        if ($paper->statusEnum() !== ExamPaperStatus::LOCKED) {
            throw ValidationException::withMessages([
                'exam_paper' => "Examination paper '{$paper->reference_number}' must be locked before calculating candidate revisions.",
            ]);
        }

        $attempts = SupplementarySpecialExam::query()
            ->where('approval_status', 'approved')
            ->where('revision_status', '!=', 'published')
            ->where('unit_id', $paper->unit_id)
            ->where('exam_type', $paper->typeEnum()->value)
            ->where(function ($q) use ($paper) {
                $q->where('exam_paper_id', $paper->id)
                    ->orWhere(function ($sq) use ($paper) {
                        $sq->whereNull('exam_paper_id')
                            ->where('exam_period_id', $paper->exam_period_id);
                    });
            })
            ->get();

        if ($attempts->isEmpty()) {
            throw ValidationException::withMessages([
                'attempts' => 'No approved unpublished candidate attempts found for this examination paper.',
            ]);
        }

        $processed = DB::transaction(function () use ($attempts, $actor, $gradingSchemeId) {
            $out = [];
            foreach ($attempts as $a) {
                $out[] = $this->calculateStagedRevision($a, $actor, $gradingSchemeId);
            }

            return $out;
        });

        return [
            'calculated_count' => count($processed),
            'items' => $processed,
        ];
    }

    /**
     * Stage 8.4-aligned governance step: Approve a staged draft result revision (still hidden from student until published).
     *
     * @return array<string, mixed>
     */
    public function approveStagedRevision(SupplementarySpecialExam $attempt, User $actor, ?string $notes = null): array
    {
        $cleanNotes = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null;

        $approved = DB::transaction(function () use ($attempt, $actor, $cleanNotes) {
            $locked = SupplementarySpecialExam::with(['studentProfile', 'unit', 'examPaper'])
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->approval_status !== 'approved') {
                throw ValidationException::withMessages([
                    'approval_status' => 'Examination attempt itself has not been approved.',
                ]);
            }

            if ($locked->revision_status === 'published') {
                throw ValidationException::withMessages([
                    'revision_status' => 'Result revision is already published.',
                ]);
            }

            if ($locked->revision_status !== 'draft_calculated') {
                throw ValidationException::withMessages([
                    'revision_status' => 'Calculate the draft result revision from locked marks before approving.',
                ]);
            }

            if (! $locked->examPaper || $locked->examPaper->statusEnum() !== ExamPaperStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Linked examination paper must remain locked before approving the result revision.',
                ]);
            }

            $mark = ExamMark::where('exam_paper_id', $locked->exam_paper_id)
                ->where('student_profile_id', $locked->student_profile_id)
                ->whereNull('deleted_at')
                ->first();

            if (! $mark || $mark->statusEnum() !== ExamMarkStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'exam_marks' => 'Candidate examination mark must remain locked before approving the result revision.',
                ]);
            }

            $locked->update([
                'revision_status' => 'approved',
                'revision_approved_by' => $actor->id,
                'revision_approved_at' => now(),
                'revision_approval_notes' => $cleanNotes,
            ]);

            $this->auditService->log(
                'supplementary_revision_approved',
                $locked,
                ['revision_status' => 'draft_calculated'],
                ['revision_status' => 'approved', 'notes' => $cleanNotes],
                sprintf('Approved staged %s result revision #%d (%s)', $locked->exam_type, $locked->id, $locked->unit?->code ?? '')
            );

            return $locked;
        });

        return $this->formatAttemptRecord(
            $approved->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer', 'calculator', 'revisionApprover'])
        );
    }

    /**
     * Publish an approved result revision into StudentUnitResult & StudentSemesterSummary while:
     * - Rejecting frozen semester transcripts (422 frozen_transcript)
     * - Enforcing optional trusted Finance clearance if configured (422 fee_clearance)
     * - Holding back withheld irregularity outcomes (422 withheld)
     * - Archiving the complete original/prior attempt snapshot into attempt_history
     *
     * @return array<string, mixed>
     */
    public function publishStagedRevision(SupplementarySpecialExam $attempt, User $actor): array
    {
        $published = DB::transaction(function () use ($attempt, $actor) {
            $locked = SupplementarySpecialExam::with(['studentProfile.user', 'unit', 'semester', 'examPaper', 'invoice'])
                ->whereKey($attempt->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->revision_status === 'published') {
                throw ValidationException::withMessages([
                    'revision_status' => 'This result revision has already been published.',
                ]);
            }

            if ($locked->revision_status !== 'approved') {
                throw ValidationException::withMessages([
                    'revision_status' => 'Result revision must be approved before it can be published.',
                ]);
            }

            if ($locked->new_result_status === 'withheld') {
                throw ValidationException::withMessages([
                    'withheld' => 'Withheld irregularity outcomes cannot be published to student portals.',
                ]);
            }

            $unitResult = StudentUnitResult::whereKey($locked->student_unit_result_id)->lockForUpdate()->firstOrFail();
            $semesterId = (int) ($locked->semester_id ?: $unitResult->semester_id);

            // Guard 1: Frozen Transcript Immutability
            $summary = StudentSemesterSummary::query()
                ->where('student_profile_id', $locked->student_profile_id)
                ->where('semester_id', $semesterId)
                ->lockForUpdate()
                ->first();

            if ($summary && $summary->is_frozen_transcript) {
                throw ValidationException::withMessages([
                    'frozen_transcript' => 'Cannot publish result revision because the student\'s official semester transcript is frozen. Unfreeze the transcript first with an authorized override reason.',
                ]);
            }

            // Guard 2: Trusted Finance Clearance (only when require_supplementary_fee_clearance is enabled)
            $financeStatus = $this->resolveTrustedFinanceStatus($locked);
            if ($financeStatus['clearance_required'] && ! $financeStatus['is_cleared']) {
                throw ValidationException::withMessages([
                    'fee_clearance' => 'Institutional examination fee clearance is required before publishing this result revision. Ensure the student\'s examination invoice is paid in Finance.',
                ]);
            }

            $now = now();

            // Preserve prior StudentUnitResult snapshot permanently
            $locked->previous_score = $unitResult->total_score;
            $locked->previous_coursework_score = $unitResult->coursework_score;
            $locked->previous_exam_score = $unitResult->exam_score;
            $locked->previous_grade = $unitResult->grade;
            $locked->previous_grade_point = $unitResult->grade_point;
            $locked->previous_result_status = $unitResult->result_status;

            $meta = is_array($unitResult->calculation_metadata) ? $unitResult->calculation_metadata : [];
            $history = is_array($meta['attempt_history'] ?? null) ? $meta['attempt_history'] : [];

            $history[] = [
                'archived_at' => $now->toIso8601String(),
                'replaced_by_attempt_id' => $locked->id,
                'replaced_by_exam_type' => $locked->exam_type,
                'replaced_by_attempt_number' => (int) $locked->attempt_number,
                'coursework_score' => (string) $unitResult->coursework_score,
                'exam_score' => (string) $unitResult->exam_score,
                'exam_percentage' => $unitResult->exam_percentage !== null ? (string) $unitResult->exam_percentage : null,
                'total_score' => (string) $unitResult->total_score,
                'grade' => $unitResult->grade,
                'grade_point' => (string) $unitResult->grade_point,
                'result_status' => $unitResult->result_status,
                'was_published' => (bool) $unitResult->is_published,
                'previous_published_at' => $unitResult->published_at?->toIso8601String(),
            ];

            $meta['attempt_history'] = $history;
            $meta['latest_remedial_attempt'] = [
                'supplementary_special_exam_id' => $locked->id,
                'exam_type' => $locked->exam_type,
                'attempt_number' => (int) $locked->attempt_number,
                'exam_paper_id' => $locked->exam_paper_id,
                'exam_paper_reference' => $locked->examPaper?->reference_number,
                'capped_grade' => $locked->capped_grade,
                'raw_total_score' => (string) $locked->raw_total_score,
                'published_at' => $now->toIso8601String(),
            ];

            $creditHours = (float) $unitResult->credit_hours;
            $gradePoint = (float) $locked->new_grade_point;
            $creditPoints = round($gradePoint * $creditHours, 2, PHP_ROUND_HALF_UP);
            $calcRemarks = $locked->calculation_metadata['remarks'] ?? (ucfirst($locked->exam_type).' Result Revision');

            $oldResultSnapshot = [
                'exam_score' => (string) $unitResult->exam_score,
                'total_score' => (string) $unitResult->total_score,
                'grade' => $unitResult->grade,
                'grade_point' => (string) $unitResult->grade_point,
                'result_status' => $unitResult->result_status,
            ];

            if (! empty($locked->calculation_metadata['grading_scheme_id'])) {
                $unitResult->grading_scheme_id = (int) $locked->calculation_metadata['grading_scheme_id'];
            }
            $unitResult->exam_score = $locked->new_exam_score;
            $unitResult->exam_percentage = $locked->new_exam_percentage;
            $unitResult->total_score = $locked->new_score;
            $unitResult->grade = $locked->new_grade;
            $unitResult->grade_point = $gradePoint;
            $unitResult->credit_points = $creditPoints;
            $unitResult->result_status = (string) $locked->new_result_status;
            $unitResult->approval_status = ResultApprovalStatus::APPROVED->value;
            $unitResult->approved_by = $locked->revision_approved_by ?? $actor->id;
            $unitResult->approved_at = $locked->revision_approved_at ?? $now;
            $unitResult->is_published = true;
            $unitResult->published_by = $actor->id;
            $unitResult->published_at = $now;
            $unitResult->remarks = (string) $calcRemarks;
            $unitResult->calculation_metadata = $meta;
            $unitResult->save();

            $locked->revision_status = 'published';
            $locked->revision_published_by = $actor->id;
            $locked->revision_published_at = $now;
            $locked->save();

            $this->consolidationService->calculateSemesterSummary((int) $locked->student_profile_id, $semesterId, true);

            $this->auditService->log(
                'supplementary_revision_published',
                $locked,
                $oldResultSnapshot,
                [
                    'exam_score' => (string) $unitResult->exam_score,
                    'total_score' => (string) $unitResult->total_score,
                    'grade' => $unitResult->grade,
                    'grade_point' => (string) $unitResult->grade_point,
                    'result_status' => $unitResult->result_status,
                    'attempt_history_count' => count($history),
                ],
                sprintf(
                    'Published %s result revision #%d for %s in %s (%s -> %s)',
                    $locked->exam_type,
                    $locked->id,
                    $locked->studentProfile?->admission_number ?? '',
                    $locked->unit?->code ?? '',
                    $oldResultSnapshot['grade'] ?? 'N/A',
                    $unitResult->grade ?? 'N/A'
                )
            );

            return $locked;
        });

        $unitCode = $published->unit?->code ?? 'your academic unit';
        $this->notifyStudentAttemptStatus(
            $published,
            ucfirst($published->exam_type).' Examination Result Published',
            "Your official {$published->exam_type} examination result for {$unitCode} has been published to your academic portal.",
            'success'
        );

        return $this->formatAttemptRecord(
            $published->fresh(['studentProfile.program', 'unit', 'semester.academicYear', 'examPeriod', 'examPaper.room', 'result', 'invoice', 'requester', 'reviewer', 'calculator', 'revisionApprover', 'revisionPublisher'])
        );
    }

    protected function notifyStudentAttemptStatus(
        SupplementarySpecialExam $attempt,
        string $title,
        string $message,
        string $level = 'info'
    ): void {
        $attempt->loadMissing('studentProfile.user');
        $studentUser = $attempt->studentProfile?->user;
        if (! $studentUser) {
            return;
        }

        app(NotificationDispatchService::class)->notifyUser(
            user: $studentUser,
            title: $title,
            message: $message,
            category: 'academic',
            actionUrl: '/academic-records?tab=supplementary',
            severity: $level,
            meta: [
                'supplementary_special_exam_id' => $attempt->id,
                'exam_type' => $attempt->exam_type,
                'unit_id' => $attempt->unit_id,
            ]
        );
    }
}
