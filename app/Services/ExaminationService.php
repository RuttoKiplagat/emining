<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ExamPeriodStatus;
use App\Enums\ExamType;
use App\Enums\TeacherAssignmentStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamPeriod;
use App\Models\Program;
use App\Models\Room;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\SupplementarySpecialExam;
use App\Models\TeacherAssignment;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\Unit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExaminationService
{
    public function __construct(protected AuditService $auditService) {}

    public function getEligibleStudents(ExamPaper $examPaper): Collection
    {
        $examPaper->loadMissing('examPeriod');
        $period = $examPaper->examPeriod;
        if (! $period) {
            return collect();
        }

        $unitId = (int) $examPaper->unit_id;
        $typeEnum = $examPaper->typeEnum();

        // Stage 8.6: Supplementary, Special & Retake exam papers derive candidates strictly
        // from approved SupplementarySpecialExam records (never including passed students).
        if ($typeEnum->isRemedial()) {
            $approvedStudentIds = SupplementarySpecialExam::query()
                ->where('unit_id', $unitId)
                ->where('exam_type', $typeEnum->value)
                ->where('approval_status', 'approved')
                ->where(function ($q) use ($examPaper) {
                    $q->where('exam_paper_id', $examPaper->id)
                        ->orWhere(function ($sq) use ($examPaper) {
                            $sq->whereNull('exam_paper_id')
                                ->where('exam_period_id', $examPaper->exam_period_id);
                        });
                })
                ->pluck('student_profile_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            if ($approvedStudentIds === []) {
                return collect();
            }

            return StudentProfile::query()
                ->where('status', 'active')
                ->whereIn('id', $approvedStudentIds)
                ->when($examPaper->program_id, function ($query, $programId) use ($period) {
                    $query->where(function ($pq) use ($programId, $period) {
                        $pq->where('program_id', $programId)
                            ->orWhereHas('enrollments', function ($eq) use ($programId, $period) {
                                $eq->where('program_id', $programId)
                                    ->where('academic_year_id', $period->academic_year_id);
                            });
                    });
                })
                ->when($examPaper->class_group_id, function ($query, $classGroupId) {
                    $query->whereHas('classes', function ($cq) use ($classGroupId) {
                        $cq->where('classes.id', $classGroupId)
                            ->where('class_student.status', 'active');
                    });
                })
                ->orderBy('admission_number')
                ->orderBy('id')
                ->get()
                ->unique('id')
                ->values();
        }

        return StudentProfile::query()
            ->where('status', 'active')
            ->when($examPaper->program_id, function ($query, $programId) use ($period) {
                $query->where(function ($pq) use ($programId, $period) {
                    $pq->where('program_id', $programId)
                        ->orWhereHas('enrollments', function ($eq) use ($programId, $period) {
                            $eq->where('program_id', $programId)
                                ->where('academic_year_id', $period->academic_year_id)
                                ->where('status', EnrollmentStatus::ACTIVE->value);
                        });
                });
            })
            ->where(function ($query) use ($period) {
                $query->whereDoesntHave('enrollments', fn ($eq) => $eq->where('academic_year_id', $period->academic_year_id))
                    ->orWhereHas('enrollments', fn ($eq) => $eq->where('academic_year_id', $period->academic_year_id)
                        ->where('status', EnrollmentStatus::ACTIVE->value));
            })
            ->when($examPaper->class_group_id, function ($query, $classGroupId) {
                $query->whereHas('classes', function ($cq) use ($classGroupId) {
                    $cq->where('classes.id', $classGroupId)
                        ->where('class_student.status', 'active');
                });
            })
            ->whereHas('unitRegistrations', function ($query) use ($unitId, $period) {
                $query->where('academic_year_id', $period->academic_year_id)
                    ->where('semester_id', $period->semester_id)
                    ->where('status', 'approved')
                    ->whereHas('items', function ($iq) use ($unitId) {
                        $iq->where('unit_id', $unitId)
                            ->where('status', 'enrolled');
                    });
            })
            ->orderBy('admission_number')
            ->orderBy('id')
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * Build server-derived marks entry progress & completion summary for an exam paper.
     *
     * @return array<string, mixed>
     */
    public function buildMarksSummary(ExamPaper $examPaper, ?Collection $eligibleStudents = null): array
    {
        $eligibleStudents ??= $this->getEligibleStudents($examPaper);
        $eligibleIds = $eligibleStudents->pluck('id')->map(fn ($id) => (int) $id)->all();
        $eligibleCount = count($eligibleIds);

        $marks = $examPaper->relationLoaded('marks')
            ? $examPaper->marks
            : $examPaper->marks()->get();

        $activeMarks = $marks->filter(fn (ExamMark $mark) => ! $mark->trashed());
        $eligibleMarkSet = $eligibleCount > 0
            ? $activeMarks->whereIn('student_profile_id', $eligibleIds)
            : collect();

        $enteredCount = $eligibleMarkSet->filter(fn (ExamMark $mark) => (bool) $mark->is_absent || $mark->score !== null)->count();
        $draftCount = $activeMarks->filter(fn (ExamMark $mark) => $mark->statusEnum() === ExamMarkStatus::DRAFT && ((bool) $mark->is_absent || $mark->score !== null))->count();
        $submittedCount = $activeMarks->filter(fn (ExamMark $mark) => $mark->statusEnum() === ExamMarkStatus::SUBMITTED)->count();
        $lockedCount = $activeMarks->filter(fn (ExamMark $mark) => $mark->statusEnum() === ExamMarkStatus::LOCKED)->count();
        $absentCount = $activeMarks->filter(fn (ExamMark $mark) => (bool) $mark->is_absent)->count();
        $irregularityCount = $activeMarks->filter(fn (ExamMark $mark) => (bool) $mark->irregularity_reported)->count();

        $paperStatus = $examPaper->statusEnum();
        $entryProgressStatus = match (true) {
            $paperStatus === ExamPaperStatus::LOCKED || ($lockedCount > 0 && $lockedCount >= $activeMarks->count() && $activeMarks->count() > 0) => 'locked',
            $paperStatus === ExamPaperStatus::SUBMITTED || ($submittedCount > 0 && $draftCount === 0 && $enteredCount >= $eligibleCount && $eligibleCount > 0) => 'submitted',
            $enteredCount > 0 || $draftCount > 0 || $paperStatus === ExamPaperStatus::MARKS_ENTRY => 'in_progress',
            default => 'not_started',
        };

        $completionPct = $eligibleCount > 0
            ? (int) min(100, round(($enteredCount / $eligibleCount) * 100))
            : ($activeMarks->count() > 0 ? 100 : 0);

        return [
            'eligible_count' => $eligibleCount,
            'entered_count' => $enteredCount,
            'missing_count' => max(0, $eligibleCount - $enteredCount),
            'draft_count' => $draftCount,
            'submitted_count' => $submittedCount,
            'locked_count' => $lockedCount,
            'absent_count' => $absentCount,
            'irregularity_count' => $irregularityCount,
            'completion_percentage' => $completionPct,
            'entry_progress_status' => $entryProgressStatus,
            'has_marks' => $enteredCount > 0 || $activeMarks->count() > 0,
        ];
    }

    /**
     * Batch-compute and attach `computed_marks_summary` to a collection of ExamPapers
     * in O(1) queries instead of N+1 queries inside ExamPaperResource::toArray().
     *
     * @param  Collection<int, ExamPaper>  $papers
     */
    public function attachMarksSummaries(Collection $papers): void
    {
        if ($papers->isEmpty()) {
            return;
        }

        $papers->loadMissing(['examPeriod', 'marks:id,exam_paper_id,student_profile_id,score,is_absent,irregularity_reported,entry_status,deleted_at']);

        $regularPapers = $papers->filter(fn (ExamPaper $p) => ! $p->typeEnum()->isRemedial());
        $remedialPapers = $papers->filter(fn (ExamPaper $p) => $p->typeEnum()->isRemedial());

        // Batch-load eligible student IDs for regular papers
        $unitIds = $regularPapers->pluck('unit_id')->filter()->unique()->values()->all();
        $semIds = $regularPapers->map(fn (ExamPaper $p) => $p->examPeriod?->semester_id)->filter()->unique()->values()->all();
        $ayIds = $regularPapers->map(fn (ExamPaper $p) => $p->examPeriod?->academic_year_id)->filter()->unique()->values()->all();
        $classIds = $regularPapers->pluck('class_group_id')->filter()->unique()->values()->all();

        $regRows = (! empty($unitIds) && ! empty($semIds) && ! empty($ayIds))
            ? DB::table('unit_registrations as ur')
                ->join('unit_registration_items as uri', 'uri.unit_registration_id', '=', 'ur.id')
                ->join('student_profiles as sp', 'sp.id', '=', 'ur.student_profile_id')
                ->whereNull('ur.deleted_at')
                ->whereNull('sp.deleted_at')
                ->where('ur.status', 'approved')
                ->where('uri.status', 'enrolled')
                ->whereIn('uri.unit_id', $unitIds)
                ->whereIn('ur.semester_id', $semIds)
                ->whereIn('ur.academic_year_id', $ayIds)
                ->select('ur.student_profile_id', 'ur.academic_year_id', 'ur.semester_id', 'uri.unit_id', 'sp.program_id', 'sp.status as student_status')
                ->get()
            : collect();

        $activeEnrolledStudentAy = (! empty($ayIds) && $regRows->isNotEmpty())
            ? DB::table('student_enrollments')
                ->whereNull('deleted_at')
                ->where('status', EnrollmentStatus::ACTIVE->value)
                ->whereIn('academic_year_id', $ayIds)
                ->whereIn('student_profile_id', $regRows->pluck('student_profile_id')->unique()->all())
                ->select('student_profile_id', 'academic_year_id')
                ->get()
                ->mapWithKeys(fn ($r) => [$r->student_profile_id.':'.$r->academic_year_id => true])
                ->all()
            : [];

        $classStudentMap = ! empty($classIds)
            ? DB::table('class_student as cs')
                ->join('student_profiles as sp', 'sp.id', '=', 'cs.student_profile_id')
                ->whereNull('sp.deleted_at')
                ->where('cs.status', 'active')
                ->whereIn('cs.class_group_id', $classIds)
                ->select('cs.class_group_id', 'cs.student_profile_id')
                ->get()
                ->groupBy('class_group_id')
                ->map(fn ($grp) => $grp->pluck('student_profile_id')->map(fn ($id) => (int) $id)->flip()->all())
                ->all()
            : [];

        foreach ($regularPapers as $paper) {
            $period = $paper->examPeriod;
            if (! $period || ! $paper->unit_id) {
                $paper->setAttribute('computed_marks_summary', $this->buildMarksSummary($paper, collect()));

                continue;
            }

            $eligibleIds = [];
            foreach ($regRows as $row) {
                if ((int) $row->unit_id !== (int) $paper->unit_id
                    || (int) $row->semester_id !== (int) $period->semester_id
                    || (int) $row->academic_year_id !== (int) $period->academic_year_id) {
                    continue;
                }
                if ($paper->program_id && (int) $row->program_id !== (int) $paper->program_id) {
                    continue;
                }
                $isActiveStudent = ($row->student_status === StudentStatus::ACTIVE->value)
                    || isset($activeEnrolledStudentAy[$row->student_profile_id.':'.$period->academic_year_id]);
                if (! $isActiveStudent) {
                    continue;
                }
                if ($paper->class_group_id && ! isset($classStudentMap[(int) $paper->class_group_id][(int) $row->student_profile_id])) {
                    continue;
                }
                $eligibleIds[(int) $row->student_profile_id] = true;
            }

            $stubCollection = collect(array_keys($eligibleIds))->map(fn ($id) => (object) ['id' => $id]);
            $paper->setAttribute('computed_marks_summary', $this->buildMarksSummary($paper, $stubCollection));
        }

        // Remedial papers are typically few; reuse authoritative eligibility logic cleanly
        foreach ($remedialPapers as $paper) {
            $paper->setAttribute('computed_marks_summary', $this->buildMarksSummary($paper));
        }
    }

    /**
     * Build merged candidate list + existing marks + authorization flags for Admin & Teacher marks entry views.
     *
     * @return array<string, mixed>
     */
    public function getCandidateRoster(ExamPaper $examPaper, ?User $actor = null): array
    {
        $examPaper->loadMissing(array_merge($this->paperDetailRelations(), [
            'marks' => fn ($q) => $q->with([
                'student.user:id,name,username,email',
                'enteredBy:id,name,username',
                'updatedBy:id,name,username',
                'submittedBy:id,name,username',
                'lockedBy:id,name,username',
            ]),
        ]));

        $eligibleStudents = $this->getEligibleStudents($examPaper)
            ->load(['user:id,name,username,email', 'program:id,code,name']);

        $canViewSensitivePii = $actor && ($actor->isSuperAdmin() || $actor->hasPermission('students.view_all'));
        $marksByStudent = $examPaper->marks->keyBy('student_profile_id');

        $candidates = $eligibleStudents->map(function (StudentProfile $student) use ($marksByStudent, $canViewSensitivePii, $examPaper) {
            /** @var ExamMark|null $mark */
            $mark = $marksByStudent->get($student->id);
            $maxScore = $mark?->max_score !== null ? (float) $mark->max_score : (float) $examPaper->max_score;
            $scoreStr = $mark && $mark->score !== null ? (string) $mark->score : null;
            $isAbsent = (bool) ($mark?->is_absent ?? false);
            $percentage = (! $isAbsent && $scoreStr !== null && $maxScore > 0)
                ? round(((float) $scoreStr / $maxScore) * 100, 2)
                : null;

            return [
                'student_profile_id' => $student->id,
                'admission_number' => $student->admission_number,
                'first_name' => $student->first_name,
                'last_name' => $student->last_name,
                'other_names' => $student->other_names,
                'full_name' => trim(implode(' ', array_filter([$student->first_name, $student->other_names, $student->last_name]))),
                'email' => $canViewSensitivePii ? $student->user?->email : null,
                'program' => $student->program ? [
                    'id' => $student->program->id,
                    'code' => $student->program->code,
                    'name' => $student->program->name,
                ] : null,
                'student_status' => $student->status instanceof \BackedEnum ? $student->status->value : $student->status,
                'is_eligible' => true,
                'mark_id' => $mark?->id,
                'score' => $scoreStr,
                'percentage' => $percentage,
                'is_absent' => $isAbsent,
                'irregularity_reported' => (bool) ($mark?->irregularity_reported ?? false),
                'entry_status' => $mark ? $mark->statusEnum()->value : ExamMarkStatus::DRAFT->value,
                'entry_status_label' => $mark ? $mark->statusEnum()->label() : 'Pending Entry',
                'remarks' => $mark?->remarks,
                'override_reason' => $mark?->override_reason,
                'entered_by' => $mark?->enteredBy ? ['id' => $mark->enteredBy->id, 'name' => $mark->enteredBy->name, 'username' => $mark->enteredBy->username] : null,
                'updated_by' => $mark?->updatedBy ? ['id' => $mark->updatedBy->id, 'name' => $mark->updatedBy->name, 'username' => $mark->updatedBy->username] : null,
                'submitted_by' => $mark?->submittedBy ? ['id' => $mark->submittedBy->id, 'name' => $mark->submittedBy->name, 'username' => $mark->submittedBy->username] : null,
                'submitted_at' => $mark?->submitted_at?->toIso8601String(),
                'locked_by' => $mark?->lockedBy ? ['id' => $mark->lockedBy->id, 'name' => $mark->lockedBy->name, 'username' => $mark->lockedBy->username] : null,
                'locked_at' => $mark?->locked_at?->toIso8601String(),
                'updated_at' => $mark?->updated_at?->toIso8601String(),
            ];
        })->values()->all();

        $summary = $this->buildMarksSummary($examPaper, $eligibleStudents);
        $paperStatus = $examPaper->statusEnum();
        $isLecturerActor = $actor && ! ($actor->isSuperAdmin() || $actor->hasAnyPermission(['exams.manage_papers', 'exams.manage_periods', 'examination.override_lock', 'examinations.approve_results']));
        $canOverride = $actor && ($actor->isSuperAdmin() || $actor->hasPermission('examination.override_lock'));
        $canLockPerm = $actor && ($actor->isSuperAdmin() || $actor->hasAnyPermission(['exams.manage_papers', 'examinations.approve_results', 'examinations.manage']));

        $canScorePerm = $actor && ($actor->isSuperAdmin() || $actor->hasAnyPermission(['exams.enter_marks', 'examinations.enter_marks', 'exams.manage_papers', 'examination.override_lock']));
        $openForEntry = $paperStatus->isOpenForMarksEntry();

        return [
            'exam_paper' => $examPaper,
            'candidates' => $candidates,
            'marks_summary' => $summary,
            'capabilities' => [
                'can_save_draft' => (bool) ($canScorePerm && ($openForEntry || ($paperStatus === ExamPaperStatus::SUBMITTED && ! $isLecturerActor) || $canOverride)),
                'can_submit' => (bool) ($canScorePerm && ($openForEntry || ($canOverride && $paperStatus !== ExamPaperStatus::CANCELLED && $paperStatus !== ExamPaperStatus::DRAFT))),
                'can_lock' => (bool) ($canLockPerm && ! in_array($paperStatus, [ExamPaperStatus::DRAFT, ExamPaperStatus::CANCELLED, ExamPaperStatus::LOCKED], true)),
                'can_override' => (bool) ($canOverride && in_array($paperStatus, [ExamPaperStatus::SUBMITTED, ExamPaperStatus::LOCKED], true)),
                'can_reopen' => (bool) ($canOverride && in_array($paperStatus, [ExamPaperStatus::SUBMITTED, ExamPaperStatus::LOCKED], true)),
                'is_locked' => $paperStatus === ExamPaperStatus::LOCKED,
                'is_submitted' => $paperStatus === ExamPaperStatus::SUBMITTED,
                'is_cancelled' => $paperStatus === ExamPaperStatus::CANCELLED,
                'is_draft_paper' => $paperStatus === ExamPaperStatus::DRAFT,
            ],
        ];
    }

    public function submitMarks(ExamPaper $examPaper, array $marks, bool $overrideLock = false): void
    {
        $actorId = auth()->id();
        $this->saveMarks(
            $examPaper,
            $marks,
            $actorId ? (int) $actorId : null,
            'legacy_submit',
            $overrideLock,
            null,
            false
        );
    }

    /**
     * Transactional Stage 8.2 controlled marks entry (draft save, final submit, or authorized override).
     *
     * @param  array<int, array<string, mixed>>  $marks
     * @return array<string, mixed>
     */
    public function saveMarks(
        ExamPaper $examPaper,
        array $marks,
        ?int $actorId = null,
        string $mode = 'draft',
        bool $overrideLock = false,
        ?string $overrideReason = null,
        bool $isLecturerActor = false
    ): array {
        if (! in_array($mode, ['draft', 'submitted', 'override', 'legacy_submit'], true)) {
            throw ValidationException::withMessages([
                'mode' => 'Invalid marks entry mode supplied.',
            ]);
        }

        return DB::transaction(function () use ($examPaper, $marks, $actorId, $mode, $overrideLock, $overrideReason, $isLecturerActor) {
            $lockedPaper = ExamPaper::with('examPeriod')->whereKey($examPaper->id)->lockForUpdate()->firstOrFail();
            $currentStatus = $lockedPaper->statusEnum();
            $isOverrideAction = $mode === 'override' || ($overrideLock && $currentStatus->isMarksSubmittedOrLocked());

            if ($currentStatus === ExamPaperStatus::CANCELLED || $currentStatus === ExamPaperStatus::DRAFT) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Marks cannot be entered for a draft or cancelled examination paper.',
                ]);
            }

            if ($currentStatus === ExamPaperStatus::LOCKED && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Examination marks are locked. An authorized override with reason is required.',
                ]);
            }

            if ($currentStatus === ExamPaperStatus::SUBMITTED && $isLecturerActor && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Examination marks have already been submitted and cannot be edited by the lecturer.',
                ]);
            }

            if ($currentStatus === ExamPaperStatus::SUBMITTED && ! $isLecturerActor && ! $overrideLock && $mode !== 'submitted') {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Submitted examination marks must be locked, reopened, or modified with override permission.',
                ]);
            }

            if ($isOverrideAction) {
                $cleanReason = trim((string) ($overrideReason ?? ''));
                if (mb_strlen($cleanReason) < 5) {
                    throw ValidationException::withMessages([
                        'override_reason' => 'A justification reason of at least 5 characters is required to override submitted or locked marks.',
                    ]);
                }
            }

            if (! $lockedPaper->typeEnum()->isRemedial() && $lockedPaper->examPeriod?->semester_id) {
                $payloadStudentIds = array_values(array_filter(array_map(
                    fn ($m) => isset($m['student_profile_id']) ? (int) $m['student_profile_id'] : 0,
                    $marks
                )));
                app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                    (int) $lockedPaper->unit_id,
                    (int) $lockedPaper->examPeriod->semester_id,
                    $payloadStudentIds !== [] ? $payloadStudentIds : null,
                    'modify primary examination marks'
                );
            }

            $eligibleStudents = $this->getEligibleStudents($lockedPaper);
            $eligibleStudentIds = $eligibleStudents->pluck('id')->map(fn ($id) => (int) $id)->all();
            $maxScoreNormalized = $this->normalizeDecimalValue($lockedPaper->max_score, 'max_score');

            $seenStudents = [];
            $savedCount = 0;
            $overrideDiffs = [];

            foreach ($marks as $index => $markData) {
                $studentId = isset($markData['student_profile_id']) ? (int) $markData['student_profile_id'] : 0;

                if (isset($seenStudents[$studentId])) {
                    throw ValidationException::withMessages([
                        "marks.{$index}.student_profile_id" => "Duplicate student record ({$studentId}) in submission payload.",
                    ]);
                }
                $seenStudents[$studentId] = true;

                if (! in_array($studentId, $eligibleStudentIds, true)) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => "Student ID {$studentId} is not an eligible candidate for this examination.",
                    ]);
                }

                $isAbsent = filter_var($markData['is_absent'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $irregularity = filter_var($markData['irregularity_reported'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $remarks = isset($markData['remarks']) && trim((string) $markData['remarks']) !== ''
                    ? trim((string) $markData['remarks'])
                    : null;

                $rawScore = $markData['score'] ?? null;
                $hasScoreInput = $rawScore !== null && $rawScore !== '';

                if ($isAbsent && $hasScoreInput) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => 'Absent candidates cannot be assigned a numeric score.',
                    ]);
                }

                $normalizedScore = null;
                if (! $isAbsent) {
                    if (! $hasScoreInput) {
                        if ($mode === 'submitted' || $mode === 'legacy_submit') {
                            throw ValidationException::withMessages([
                                "marks.{$studentId}" => 'A score must be provided if the candidate is not absent.',
                            ]);
                        }
                    } else {
                        $normalizedScore = $this->normalizeDecimalValue($rawScore, "marks.{$studentId}");
                        if ($this->compareDecimals($normalizedScore, '0.00') < 0 || $this->compareDecimals($normalizedScore, $maxScoreNormalized) > 0) {
                            throw ValidationException::withMessages([
                                "marks.{$studentId}" => "Score must be between 0 and {$lockedPaper->max_score}.",
                            ]);
                        }
                    }
                }

                $existing = ExamMark::withTrashed()
                    ->where('exam_paper_id', $lockedPaper->id)
                    ->where('student_profile_id', $studentId)
                    ->lockForUpdate()
                    ->first();

                if ($existing && ! $existing->trashed() && $existing->statusEnum() === ExamMarkStatus::LOCKED && ! $overrideLock) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => 'Individual mark record is locked and cannot be edited without override permission.',
                    ]);
                }

                // Skip untouched blank row in draft mode if no record exists yet
                if (! $existing && $mode === 'draft' && ! $isAbsent && $normalizedScore === null && ! $irregularity && $remarks === null) {
                    continue;
                }

                $targetEntryStatus = match ($mode) {
                    'draft' => ($isOverrideAction && $currentStatus === ExamPaperStatus::LOCKED) ? ExamMarkStatus::LOCKED->value : ExamMarkStatus::DRAFT->value,
                    'override' => $currentStatus === ExamPaperStatus::LOCKED ? ExamMarkStatus::LOCKED->value : ExamMarkStatus::SUBMITTED->value,
                    'submitted', 'legacy_submit' => ($existing && $currentStatus === ExamPaperStatus::LOCKED && $overrideLock) ? ExamMarkStatus::LOCKED->value : ExamMarkStatus::SUBMITTED->value,
                };

                $payload = [
                    'score' => $isAbsent ? null : $normalizedScore,
                    'max_score' => $maxScoreNormalized,
                    'is_absent' => $isAbsent,
                    'irregularity_reported' => $irregularity,
                    'entry_status' => $targetEntryStatus,
                    'remarks' => $remarks,
                    'updated_by' => $actorId,
                ];

                if ($mode === 'submitted') {
                    $payload['submitted_by'] = $actorId;
                    $payload['submitted_at'] = now();
                }

                if ($isOverrideAction && trim((string) ($overrideReason ?? '')) !== '') {
                    $payload['override_reason'] = trim((string) $overrideReason);
                }

                if ($existing) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }

                    $oldSnapshot = [
                        'score' => $existing->score !== null ? (string) $existing->score : null,
                        'is_absent' => (bool) $existing->is_absent,
                        'irregularity_reported' => (bool) $existing->irregularity_reported,
                        'entry_status' => $existing->statusEnum()->value,
                    ];

                    if (! $existing->entered_by && $actorId) {
                        $payload['entered_by'] = $actorId;
                    }

                    $existing->update($payload);
                    $savedCount++;

                    if ($isOverrideAction) {
                        $overrideDiffs[$studentId] = [
                            'old' => $oldSnapshot,
                            'new' => [
                                'score' => $payload['score'],
                                'is_absent' => $payload['is_absent'],
                                'irregularity_reported' => $payload['irregularity_reported'],
                                'entry_status' => $payload['entry_status'],
                            ],
                        ];
                    }
                } else {
                    $payload['entered_by'] = $actorId;
                    ExamMark::create(array_merge([
                        'exam_paper_id' => $lockedPaper->id,
                        'student_profile_id' => $studentId,
                    ], $payload));
                    $savedCount++;

                    if ($isOverrideAction) {
                        $overrideDiffs[$studentId] = [
                            'old' => null,
                            'new' => [
                                'score' => $payload['score'],
                                'is_absent' => $payload['is_absent'],
                                'irregularity_reported' => $payload['irregularity_reported'],
                                'entry_status' => $payload['entry_status'],
                            ],
                        ];
                    }
                }
            }

            // Finalize submission: validate all eligible students have a valid mark or absent flag
            if ($mode === 'submitted') {
                $persistedMarks = ExamMark::where('exam_paper_id', $lockedPaper->id)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('student_profile_id');

                $incompleteStudents = [];
                foreach ($eligibleStudentIds as $eid) {
                    /** @var ExamMark|null $m */
                    $m = $persistedMarks->get($eid);
                    if (! $m || (! $m->is_absent && $m->score === null)) {
                        $incompleteStudents[] = $eid;
                    }
                }

                if ($incompleteStudents !== []) {
                    throw ValidationException::withMessages([
                        'marks' => sprintf(
                            'All eligible candidates must have either a numeric score or Absent checked before submission (%d candidate(s) incomplete).',
                            count($incompleteStudents)
                        ),
                    ]);
                }

                if ($currentStatus !== ExamPaperStatus::LOCKED) {
                    ExamMark::where('exam_paper_id', $lockedPaper->id)
                        ->whereNull('deleted_at')
                        ->update([
                            'entry_status' => ExamMarkStatus::SUBMITTED->value,
                            'submitted_by' => $actorId,
                            'submitted_at' => now(),
                            'updated_by' => $actorId,
                        ]);

                    $lockedPaper->update([
                        'status' => ExamPaperStatus::SUBMITTED->value,
                        'updated_by' => $actorId ?? $lockedPaper->updated_by,
                    ]);
                }
            } elseif ($mode === 'draft' && in_array($currentStatus, [
                ExamPaperStatus::SCHEDULED,
                ExamPaperStatus::APPROVED,
                ExamPaperStatus::IN_PROGRESS,
                ExamPaperStatus::COMPLETED,
            ], true)) {
                $lockedPaper->update([
                    'status' => ExamPaperStatus::MARKS_ENTRY->value,
                    'updated_by' => $actorId ?? $lockedPaper->updated_by,
                ]);
            }

            $auditAction = match (true) {
                $isOverrideAction => 'marks_override_correction',
                $mode === 'submitted' || $mode === 'legacy_submit' => 'marks_submitted',
                default => 'marks_saved_draft',
            };

            $this->auditService->log(
                $auditAction,
                $lockedPaper,
                $isOverrideAction ? ['changes' => $overrideDiffs] : ['previous_status' => $currentStatus->value],
                [
                    'mode' => $mode,
                    'saved_count' => $savedCount,
                    'paper_status' => $lockedPaper->fresh()->status,
                    'override_reason' => $isOverrideAction ? trim((string) $overrideReason) : null,
                ],
                sprintf(
                    'ExamPaper %s %s (%d record(s) processed%s)',
                    $lockedPaper->reference_number,
                    $auditAction,
                    $savedCount,
                    $isOverrideAction && $overrideReason ? "; Reason: {$overrideReason}" : ''
                )
            );

            if ($savedCount > 0) {
                $lockedPaper->loadMissing('examPeriod');
                if ($lockedPaper->typeEnum()->isRemedial()) {
                    $this->invalidateUnpublishedRemedialRevisions(
                        $lockedPaper,
                        "Remedial examination marks modified on {$lockedPaper->reference_number}",
                        $actorId
                    );
                } elseif ($lockedPaper->examPeriod?->semester_id) {
                    app(ResultConsolidationService::class)->invalidateUnpublishedApprovals(
                        (int) $lockedPaper->unit_id,
                        (int) $lockedPaper->examPeriod->semester_id,
                        "Examination marks modified on {$lockedPaper->reference_number}",
                        $actorId
                    );
                }
            }

            return $this->getCandidateRoster($lockedPaper->fresh($this->paperDetailRelations()), $actorId ? User::find($actorId) : null);
        });
    }

    /**
     * Lock an examination's marks for official oversight / subsequent Stage 8.3 processing.
     *
     * @return array<string, mixed>
     */
    public function lockExamMarks(ExamPaper $examPaper, int $actorId): array
    {
        return DB::transaction(function () use ($examPaper, $actorId) {
            $lockedPaper = ExamPaper::with('examPeriod')->whereKey($examPaper->id)->lockForUpdate()->firstOrFail();
            $currentStatus = $lockedPaper->statusEnum();

            if (in_array($currentStatus, [ExamPaperStatus::DRAFT, ExamPaperStatus::CANCELLED], true)) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Cannot lock marks for a draft or cancelled examination paper.',
                ]);
            }

            if ($currentStatus === ExamPaperStatus::LOCKED) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Examination marks are already locked.',
                ]);
            }

            $marks = ExamMark::where('exam_paper_id', $lockedPaper->id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->get();

            if ($marks->isEmpty()) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Cannot lock examination marks before any marks have been entered.',
                ]);
            }

            foreach ($marks as $m) {
                if (! $m->is_absent && $m->score === null) {
                    throw ValidationException::withMessages([
                        'exam_paper' => 'All non-absent candidate marks must have a numeric score before locking.',
                    ]);
                }
            }

            $now = now();
            ExamMark::where('exam_paper_id', $lockedPaper->id)
                ->whereNull('deleted_at')
                ->update([
                    'entry_status' => ExamMarkStatus::LOCKED->value,
                    'locked_by' => $actorId,
                    'locked_at' => $now,
                    'updated_by' => $actorId,
                ]);

            $lockedPaper->update([
                'status' => ExamPaperStatus::LOCKED->value,
                'updated_by' => $actorId,
            ]);

            $this->auditService->log(
                'marks_locked',
                $lockedPaper,
                ['status' => $currentStatus->value],
                ['status' => ExamPaperStatus::LOCKED->value, 'locked_marks_count' => $marks->count()],
                sprintf('Locked %d exam mark record(s) for %s', $marks->count(), $lockedPaper->reference_number)
            );

            return $this->getCandidateRoster($lockedPaper->fresh($this->paperDetailRelations()), User::find($actorId));
        });
    }

    /**
     * Reopen submitted or locked marks to draft/marks_entry with mandatory audit justification.
     *
     * @return array<string, mixed>
     */
    public function reopenExamMarks(ExamPaper $examPaper, int $actorId, string $reason): array
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A justification reason of at least 5 characters is required to reopen marks.',
            ]);
        }

        return DB::transaction(function () use ($examPaper, $actorId, $cleanReason) {
            $lockedPaper = ExamPaper::with('examPeriod')->whereKey($examPaper->id)->lockForUpdate()->firstOrFail();
            $currentStatus = $lockedPaper->statusEnum();

            if (! in_array($currentStatus, [ExamPaperStatus::SUBMITTED, ExamPaperStatus::LOCKED], true)) {
                throw ValidationException::withMessages([
                    'exam_paper' => 'Only submitted or locked exam papers can be reopened for correction.',
                ]);
            }

            if (! $lockedPaper->typeEnum()->isRemedial() && $lockedPaper->examPeriod?->semester_id) {
                app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                    (int) $lockedPaper->unit_id,
                    (int) $lockedPaper->examPeriod->semester_id,
                    null,
                    'reopen primary examination marks'
                );
            }

            ExamMark::where('exam_paper_id', $lockedPaper->id)
                ->whereNull('deleted_at')
                ->update([
                    'entry_status' => ExamMarkStatus::DRAFT->value,
                    'override_reason' => $cleanReason,
                    'updated_by' => $actorId,
                ]);

            $lockedPaper->update([
                'status' => ExamPaperStatus::MARKS_ENTRY->value,
                'updated_by' => $actorId,
            ]);

            if ($lockedPaper->typeEnum()->isRemedial()) {
                $this->invalidateUnpublishedRemedialRevisions(
                    $lockedPaper,
                    "Remedial exam paper {$lockedPaper->reference_number} marks reopened: {$cleanReason}",
                    $actorId
                );
            } elseif ($lockedPaper->examPeriod?->semester_id) {
                app(ResultConsolidationService::class)->invalidateUnpublishedApprovals(
                    (int) $lockedPaper->unit_id,
                    (int) $lockedPaper->examPeriod->semester_id,
                    "Exam paper {$lockedPaper->reference_number} marks reopened: {$cleanReason}",
                    $actorId
                );
            }

            $this->auditService->log(
                'marks_reopened',
                $lockedPaper,
                ['status' => $currentStatus->value],
                ['status' => ExamPaperStatus::MARKS_ENTRY->value, 'reason' => $cleanReason],
                sprintf('Reopened exam marks for %s from %s to marks_entry: %s', $lockedPaper->reference_number, $currentStatus->value, $cleanReason)
            );

            return $this->getCandidateRoster($lockedPaper->fresh($this->paperDetailRelations()), User::find($actorId));
        });
    }

    protected function normalizeDecimalValue(mixed $value, string $field = 'score'): string
    {
        if (is_bool($value) || (! is_int($value) && ! is_float($value) && ! is_string($value))) {
            throw ValidationException::withMessages([
                $field => 'Score must be a valid decimal number.',
            ]);
        }

        $str = trim((string) $value);
        if (! preg_match('/^-?\d+(\.\d{1,2})?$/', $str)) {
            throw ValidationException::withMessages([
                $field => 'Score must be a valid numeric value with at most 2 decimal places.',
            ]);
        }

        $isNeg = str_starts_with($str, '-');
        $unsigned = $isNeg ? substr($str, 1) : $str;
        [$intPart, $decPart] = array_pad(explode('.', $unsigned, 2), 2, '');
        $decPart = str_pad(substr($decPart, 0, 2), 2, '0');
        $intPart = ltrim($intPart, '0') ?: '0';

        return ($isNeg ? '-' : '')."{$intPart}.{$decPart}";
    }

    protected function compareDecimals(string $left, string $right): int
    {
        if (function_exists('bccomp')) {
            return bccomp($left, $right, 2);
        }

        $toInt = static function (string $val): int {
            $neg = str_starts_with($val, '-');
            $u = $neg ? substr($val, 1) : $val;
            [$i, $d] = array_pad(explode('.', $u, 2), 2, '00');
            $cents = ((int) $i * 100) + (int) str_pad(substr($d, 0, 2), 2, '0');

            return $neg ? -$cents : $cents;
        };

        return $toInt($left) <=> $toInt($right);
    }

    public function createExamPeriod(array $data, int $actorId): ExamPeriod
    {
        return DB::transaction(function () use ($data, $actorId) {
            $validated = $this->validatePeriodIntegrity($data);

            $year = substr((string) $validated['start_date'], 0, 4);
            $code = ! empty($validated['code'])
                ? strtoupper(trim((string) $validated['code']))
                : $this->generateUniquePeriodCode($year);

            $this->assertUniquePeriodCode($code);

            $period = ExamPeriod::create([
                'code' => $code,
                'name' => trim((string) $validated['name']),
                'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
                'academic_year_id' => (int) $validated['academic_year_id'],
                'semester_id' => (int) $validated['semester_id'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'status' => $validated['status'] ?? ExamPeriodStatus::DRAFT->value,
                'created_by' => $actorId,
                'updated_by' => $actorId,
            ]);

            return $period->fresh(['academicYear', 'semester', 'creator'])->loadCount('papers');
        });
    }

    public function updateExamPeriod(ExamPeriod $period, array $data, int $actorId, bool $overrideLock = false): ExamPeriod
    {
        return DB::transaction(function () use ($period, $data, $actorId, $overrideLock) {
            $locked = ExamPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            $currentEnum = $locked->statusEnum();

            if ($currentEnum->isTerminal() && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot modify a completed, cancelled, or locked exam period without override permission.',
                ]);
            }

            if (isset($data['status']) && $data['status'] !== $currentEnum->value) {
                $targetEnum = ExamPeriodStatus::tryFrom((string) $data['status']);
                if (! $targetEnum || (! $currentEnum->canTransitionTo($targetEnum) && ! $overrideLock)) {
                    throw ValidationException::withMessages([
                        'status' => "Invalid exam period status transition from {$currentEnum->label()} to {$data['status']}.",
                    ]);
                }
            }

            $merged = array_merge([
                'code' => $locked->code,
                'name' => $locked->name,
                'description' => $locked->description,
                'academic_year_id' => $locked->academic_year_id,
                'semester_id' => $locked->semester_id,
                'start_date' => $locked->start_date?->format('Y-m-d'),
                'end_date' => $locked->end_date?->format('Y-m-d'),
                'status' => $currentEnum->value,
            ], $data);

            $validated = $this->validatePeriodIntegrity($merged, $locked->id);

            if (! empty($validated['code'])) {
                $code = strtoupper(trim((string) $validated['code']));
                $this->assertUniquePeriodCode($code, $locked->id);
                $validated['code'] = $code;
            }

            $outOfBoundsPaper = ExamPaper::where('exam_period_id', $locked->id)
                ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
                ->whereNotNull('exam_date')
                ->where(function ($q) use ($validated) {
                    $q->whereDate('exam_date', '<', $validated['start_date'])
                        ->orWhereDate('exam_date', '>', $validated['end_date']);
                })
                ->first();

            if ($outOfBoundsPaper) {
                throw ValidationException::withMessages([
                    'start_date' => "Cannot adjust period dates because scheduled paper {$outOfBoundsPaper->reference_number} falls outside {$validated['start_date']} to {$validated['end_date']}.",
                ]);
            }

            $locked->update([
                'code' => $validated['code'] ?? $locked->code,
                'name' => trim((string) $validated['name']),
                'description' => isset($validated['description']) ? trim((string) $validated['description']) : null,
                'academic_year_id' => (int) $validated['academic_year_id'],
                'semester_id' => (int) $validated['semester_id'],
                'start_date' => $validated['start_date'],
                'end_date' => $validated['end_date'],
                'status' => $validated['status'],
                'updated_by' => $actorId,
            ]);

            return $locked->fresh(['academicYear', 'semester', 'creator'])->loadCount('papers');
        });
    }

    public function transitionExamPeriod(ExamPeriod $period, string $targetStatus, int $actorId, ?string $notes = null, bool $overrideLock = false): ExamPeriod
    {
        return DB::transaction(function () use ($period, $targetStatus, $actorId, $notes, $overrideLock) {
            $locked = ExamPeriod::whereKey($period->id)->lockForUpdate()->firstOrFail();
            $current = $locked->statusEnum();
            $target = ExamPeriodStatus::tryFrom($targetStatus);

            if (! $target) {
                throw ValidationException::withMessages(['status' => 'Invalid target exam period status.']);
            }

            if ($current === $target) {
                return $locked->fresh(['academicYear', 'semester', 'creator'])->loadCount('papers');
            }

            if (! $current->canTransitionTo($target) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'status' => "Transition from {$current->label()} to {$target->label()} is not permitted.",
                ]);
            }

            $locked->update([
                'status' => $target->value,
                'updated_by' => $actorId,
            ]);

            $this->auditService->log(
                'status_transition',
                $locked,
                ['status' => $current->value],
                ['status' => $target->value, 'notes' => $notes],
                sprintf('ExamPeriod %s transitioned from %s to %s%s', $locked->code, $current->value, $target->value, $notes ? ": {$notes}" : '')
            );

            return $locked->fresh(['academicYear', 'semester', 'creator'])->loadCount('papers');
        });
    }

    public function createExamPaper(array $data, int $actorId): ExamPaper
    {
        return DB::transaction(function () use ($data, $actorId) {
            $period = ExamPeriod::with(['academicYear', 'semester'])
                ->whereKey((int) $data['exam_period_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $payload = $this->prepareAndValidatePaperPayload($data, $period, null, $actorId, false);

            $statusEnum = ExamPaperStatus::tryFrom((string) $payload['status']) ?? ExamPaperStatus::DRAFT;
            if (in_array($statusEnum, [ExamPaperStatus::SCHEDULED, ExamPaperStatus::APPROVED], true)) {
                $payload['scheduled_by'] = $actorId;
                $payload['scheduled_at'] = now();
            }
            if ($statusEnum === ExamPaperStatus::APPROVED) {
                $payload['approved_by'] = $actorId;
                $payload['approved_at'] = now();
            }

            $payload['created_by'] = $actorId;
            $payload['updated_by'] = $actorId;

            $paper = ExamPaper::create($payload);

            return $paper->fresh($this->paperDetailRelations());
        });
    }

    public function updateExamPaper(ExamPaper $examPaper, array $data, int $actorId, bool $overrideLock = false): ExamPaper
    {
        return DB::transaction(function () use ($examPaper, $data, $actorId, $overrideLock) {
            $locked = ExamPaper::with(['examPeriod', 'unit'])
                ->whereKey($examPaper->id)
                ->lockForUpdate()
                ->firstOrFail();

            $currentStatus = $locked->statusEnum();
            $targetStatusStr = $data['status'] ?? $currentStatus->value;
            $targetEnum = ExamPaperStatus::tryFrom((string) $targetStatusStr);

            if (! $targetEnum) {
                throw ValidationException::withMessages(['status' => 'Invalid exam paper status supplied.']);
            }

            if (in_array($currentStatus, [
                ExamPaperStatus::COMPLETED,
                ExamPaperStatus::CANCELLED,
                ExamPaperStatus::LOCKED,
            ], true) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot modify a completed, cancelled, or locked exam paper without override permission.',
                ]);
            }

            // Preserve legacy lock behavior on approved/in_progress unless it is an allowed pure transition or authorized override
            $isPureStatusTransition = array_keys($data) === ['status'] || (array_key_exists('status', $data) && count(array_diff(array_keys($data), ['status', 'cancellation_reason'])) === 0);
            if ($currentStatus === ExamPaperStatus::APPROVED && ! $overrideLock && ! ($isPureStatusTransition && $currentStatus->canTransitionTo($targetEnum))) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot modify an approved or locked exam paper without override permission.',
                ]);
            }

            if ($currentStatus === ExamPaperStatus::IN_PROGRESS && ! $overrideLock && ! ($isPureStatusTransition && $currentStatus->canTransitionTo($targetEnum))) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot modify schedule fields while an examination is in progress.',
                ]);
            }

            if ($targetEnum !== $currentStatus && ! $currentStatus->canTransitionTo($targetEnum) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'status' => "Invalid lifecycle transition from {$currentStatus->label()} to {$targetEnum->label()}.",
                ]);
            }

            if (! $locked->typeEnum()->isRemedial() && $locked->examPeriod?->semester_id) {
                $scoringMutated = array_intersect(array_keys($data), ['max_score', 'weight', 'unit_id', 'exam_period_id', 'status']) !== [];
                if ($scoringMutated) {
                    app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                        (int) $locked->unit_id,
                        (int) $locked->examPeriod->semester_id,
                        null,
                        'alter a primary examination paper'
                    );
                }
            }

            if (array_key_exists('max_score', $data)) {
                $highestRecorded = ExamMark::where('exam_paper_id', $locked->id)
                    ->whereNotNull('score')
                    ->max('score');

                if ($highestRecorded !== null && (float) $data['max_score'] < (float) $highestRecorded) {
                    throw ValidationException::withMessages([
                        'max_score' => "Maximum score cannot be lowered below highest recorded mark ({$highestRecorded}).",
                    ]);
                }
            }

            if ($targetEnum === ExamPaperStatus::CANCELLED && trim((string) ($data['cancellation_reason'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'cancellation_reason' => 'A cancellation reason is required when cancelling an examination.',
                ]);
            }

            $periodId = (int) ($data['exam_period_id'] ?? $locked->exam_period_id);
            $period = ExamPeriod::with(['academicYear', 'semester'])
                ->whereKey($periodId)
                ->lockForUpdate()
                ->firstOrFail();

            $merged = array_merge([
                'reference_number' => $locked->reference_number,
                'title' => $locked->title,
                'exam_period_id' => $locked->exam_period_id,
                'program_id' => $locked->program_id,
                'unit_id' => $locked->unit_id,
                'academic_level' => $locked->academic_level,
                'class_group_id' => $locked->class_group_id,
                'exam_type' => $locked->exam_type ?: ExamType::END_OF_SEMESTER->value,
                'exam_date' => $locked->exam_date?->format('Y-m-d'),
                'start_time' => $locked->start_time ? substr((string) $locked->start_time, 0, 5) : null,
                'end_time' => $locked->end_time ? substr((string) $locked->end_time, 0, 5) : null,
                'duration_minutes' => $locked->duration_minutes,
                'room_id' => $locked->room_id,
                'venue' => $locked->venue,
                'invigilator_id' => $locked->invigilator_id,
                'max_score' => $locked->max_score,
                'weight' => $locked->weight,
                'instructions' => $locked->instructions,
                'status' => $targetEnum->value,
            ], $data);

            // Preserve legacy transition if schedule fields were NOT edited
            $scheduleFieldsTouched = count(array_intersect(array_keys($data), [
                'exam_period_id', 'unit_id', 'program_id', 'class_group_id', 'exam_type', 'exam_date', 'start_time', 'end_time', 'duration_minutes', 'room_id', 'venue', 'invigilator_id',
            ])) > 0;

            $requireCompleteSlot = in_array($targetEnum, [ExamPaperStatus::SCHEDULED, ExamPaperStatus::APPROVED, ExamPaperStatus::IN_PROGRESS], true)
                && ($scheduleFieldsTouched || ($targetEnum !== $currentStatus && $targetEnum !== ExamPaperStatus::LOCKED));

            if ($targetEnum === ExamPaperStatus::CANCELLED) {
                $requireCompleteSlot = false;
            }

            // Do not retroactively block pure marks/lock transitions on legacy papers lacking room/time unless touched
            if ($isPureStatusTransition && in_array($targetEnum, [ExamPaperStatus::LOCKED, ExamPaperStatus::MARKS_ENTRY, ExamPaperStatus::SUBMITTED, ExamPaperStatus::APPROVED], true) && ! $locked->exam_date && ! $locked->start_time) {
                $requireCompleteSlot = false;
            }

            $payload = $this->prepareAndValidatePaperPayload(
                $merged,
                $period,
                $locked,
                $actorId,
                $overrideLock,
                $requireCompleteSlot
            );

            if ($targetEnum === ExamPaperStatus::SCHEDULED && ! $locked->scheduled_at) {
                $payload['scheduled_by'] = $actorId;
                $payload['scheduled_at'] = now();
            }
            if ($targetEnum === ExamPaperStatus::APPROVED && ! $locked->approved_at) {
                $payload['approved_by'] = $actorId;
                $payload['approved_at'] = now();
            }
            if ($targetEnum === ExamPaperStatus::IN_PROGRESS && ! $locked->started_at) {
                $payload['started_at'] = now();
            }
            if ($targetEnum === ExamPaperStatus::COMPLETED && ! $locked->completed_at) {
                $payload['completed_at'] = now();
            }
            if ($targetEnum === ExamPaperStatus::CANCELLED) {
                $payload['cancellation_reason'] = trim((string) $data['cancellation_reason']);
                $payload['cancelled_by'] = $actorId;
                $payload['cancelled_at'] = now();
            }

            $payload['updated_by'] = $actorId;

            $locked->update($payload);

            if ($targetEnum === ExamPaperStatus::LOCKED) {
                ExamMark::where('exam_paper_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->update([
                        'entry_status' => ExamMarkStatus::LOCKED->value,
                        'locked_by' => $actorId,
                        'locked_at' => now(),
                        'updated_by' => $actorId,
                    ]);
            }

            if ($period?->semester_id && ($targetEnum !== ExamPaperStatus::LOCKED || array_intersect(array_keys($data), ['max_score', 'weight', 'unit_id']) !== [])) {
                app(ResultConsolidationService::class)->invalidateUnpublishedApprovals(
                    (int) $locked->unit_id,
                    (int) $period->semester_id,
                    "Examination paper {$locked->reference_number} updated",
                    $actorId
                );
            }

            return $locked->fresh($this->paperDetailRelations());
        });
    }

    public function transitionExamPaper(ExamPaper $examPaper, string $targetStatus, int $actorId, ?string $reason = null, bool $overrideLock = false): ExamPaper
    {
        return DB::transaction(function () use ($examPaper, $targetStatus, $actorId, $reason, $overrideLock) {
            $locked = ExamPaper::with(['examPeriod', 'unit'])->whereKey($examPaper->id)->lockForUpdate()->firstOrFail();
            $current = $locked->statusEnum();
            $target = ExamPaperStatus::tryFrom($targetStatus);

            if (! $target) {
                throw ValidationException::withMessages(['status' => 'Invalid target examination status.']);
            }

            if ($current === $target) {
                return $locked->fresh($this->paperDetailRelations());
            }

            if (! $current->canTransitionTo($target) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'status' => "Transition from {$current->label()} to {$target->label()} is not permitted.",
                ]);
            }

            if ($target === ExamPaperStatus::CANCELLED && trim((string) $reason) === '') {
                throw ValidationException::withMessages([
                    'reason' => 'A clear reason is required when cancelling a scheduled examination.',
                ]);
            }

            $period = ExamPeriod::with(['academicYear', 'semester'])
                ->whereKey($locked->exam_period_id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($target, [ExamPaperStatus::SCHEDULED, ExamPaperStatus::APPROVED, ExamPaperStatus::IN_PROGRESS], true)) {
                $merged = [
                    'reference_number' => $locked->reference_number,
                    'title' => $locked->title,
                    'exam_period_id' => $locked->exam_period_id,
                    'program_id' => $locked->program_id,
                    'unit_id' => $locked->unit_id,
                    'academic_level' => $locked->academic_level,
                    'class_group_id' => $locked->class_group_id,
                    'exam_type' => $locked->exam_type ?: ExamType::END_OF_SEMESTER->value,
                    'exam_date' => $locked->exam_date?->format('Y-m-d'),
                    'start_time' => $locked->start_time ? substr((string) $locked->start_time, 0, 5) : null,
                    'end_time' => $locked->end_time ? substr((string) $locked->end_time, 0, 5) : null,
                    'duration_minutes' => $locked->duration_minutes,
                    'room_id' => $locked->room_id,
                    'venue' => $locked->venue,
                    'invigilator_id' => $locked->invigilator_id,
                    'max_score' => $locked->max_score,
                    'weight' => $locked->weight,
                    'instructions' => $locked->instructions,
                    'status' => $target->value,
                ];

                $this->prepareAndValidatePaperPayload($merged, $period, $locked, $actorId, $overrideLock, true);
            }

            $updates = [
                'status' => $target->value,
                'updated_by' => $actorId,
            ];

            if ($target === ExamPaperStatus::SCHEDULED) {
                $updates['scheduled_by'] = $actorId;
                $updates['scheduled_at'] = $locked->scheduled_at ?? now();
            } elseif ($target === ExamPaperStatus::APPROVED) {
                $updates['approved_by'] = $actorId;
                $updates['approved_at'] = $locked->approved_at ?? now();
            } elseif ($target === ExamPaperStatus::IN_PROGRESS) {
                $updates['started_at'] = $locked->started_at ?? now();
            } elseif ($target === ExamPaperStatus::COMPLETED) {
                $updates['completed_at'] = $locked->completed_at ?? now();
            } elseif ($target === ExamPaperStatus::CANCELLED) {
                $updates['cancellation_reason'] = trim((string) $reason);
                $updates['cancelled_by'] = $actorId;
                $updates['cancelled_at'] = now();
            }

            $locked->update($updates);

            if ($target === ExamPaperStatus::LOCKED) {
                ExamMark::where('exam_paper_id', $locked->id)
                    ->whereNull('deleted_at')
                    ->update([
                        'entry_status' => ExamMarkStatus::LOCKED->value,
                        'locked_by' => $actorId,
                        'locked_at' => now(),
                        'updated_by' => $actorId,
                    ]);
            }

            $this->auditService->log(
                'status_transition',
                $locked,
                ['status' => $current->value],
                ['status' => $target->value, 'reason' => $reason],
                sprintf('ExamPaper %s transitioned from %s to %s%s', $locked->reference_number, $current->value, $target->value, $reason ? ": {$reason}" : '')
            );

            return $locked->fresh($this->paperDetailRelations());
        });
    }

    /**
     * @return array<int, string>
     */
    public function paperDetailRelations(): array
    {
        return [
            'examPeriod.academicYear',
            'examPeriod.semester',
            'program',
            'unit',
            'classGroup',
            'room',
            'invigilator',
            'scheduler:id,name,username',
            'approver:id,name,username',
            'canceller:id,name,username',
            'creator:id,name,username',
            'updater:id,name,username',
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function validatePeriodIntegrity(array $data, ?int $excludePeriodId = null): array
    {
        $academicYear = AcademicYear::whereKey((int) $data['academic_year_id'])->first();
        if (! $academicYear || ! $academicYear->is_active) {
            throw ValidationException::withMessages([
                'academic_year_id' => 'Selected academic year is inactive or invalid.',
            ]);
        }

        $semester = Semester::whereKey((int) $data['semester_id'])->first();
        if (! $semester || ! $semester->is_active) {
            throw ValidationException::withMessages([
                'semester_id' => 'Selected semester is inactive or invalid.',
            ]);
        }

        if ((int) $semester->academic_year_id !== (int) $academicYear->id) {
            throw ValidationException::withMessages([
                'semester_id' => 'Selected semester does not belong to the chosen academic year.',
            ]);
        }

        $start = Carbon::parse((string) $data['start_date'])->startOfDay();
        $end = Carbon::parse((string) $data['end_date'])->startOfDay();

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'end_date' => 'Exam period end date must be on or after the start date.',
            ]);
        }

        $normalizedName = mb_strtolower(trim((string) $data['name']));
        $dupNameExists = ExamPeriod::query()
            ->where('academic_year_id', $academicYear->id)
            ->where('semester_id', $semester->id)
            ->where('status', '!=', ExamPeriodStatus::CANCELLED->value)
            ->whereRaw('LOWER(name) = ?', [$normalizedName])
            ->when($excludePeriodId, fn ($q) => $q->where('id', '!=', $excludePeriodId))
            ->exists();

        if ($dupNameExists) {
            throw ValidationException::withMessages([
                'name' => 'An exam period with this name already exists in the selected academic term.',
            ]);
        }

        $data['start_date'] = $start->format('Y-m-d');
        $data['end_date'] = $end->format('Y-m-d');

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function prepareAndValidatePaperPayload(
        array $data,
        ExamPeriod $period,
        ?ExamPaper $existingPaper,
        int $actorId,
        bool $overrideLock,
        ?bool $forceRequireSlot = null
    ): array {
        if ($period->statusEnum()->isTerminal() && ! $overrideLock) {
            throw ValidationException::withMessages([
                'exam_period_id' => 'Cannot schedule or modify exams under a completed, cancelled, or locked exam period.',
            ]);
        }

        if (! $period->academicYear || ! $period->academicYear->is_active) {
            throw ValidationException::withMessages([
                'exam_period_id' => 'The exam period belongs to an inactive academic year.',
            ]);
        }

        if (! $period->semester || ! $period->semester->is_active || (int) $period->semester->academic_year_id !== (int) $period->academic_year_id) {
            throw ValidationException::withMessages([
                'exam_period_id' => 'The exam period has an inactive or mismatched semester association.',
            ]);
        }

        $unit = Unit::whereKey((int) $data['unit_id'])->lockForUpdate()->first();
        if (! $unit || ! $unit->is_active) {
            throw ValidationException::withMessages([
                'unit_id' => 'Selected academic unit is inactive or unavailable.',
            ]);
        }

        $programId = ! empty($data['program_id']) ? (int) $data['program_id'] : null;
        $program = null;
        if ($programId !== null) {
            $program = Program::whereKey($programId)->first();
            if (! $program || ! $program->is_active) {
                throw ValidationException::withMessages([
                    'program_id' => 'Selected program is inactive or invalid.',
                ]);
            }
        }

        $classGroupId = ! empty($data['class_group_id']) ? (int) $data['class_group_id'] : null;
        $classGroup = null;
        if ($classGroupId !== null) {
            $classGroup = ClassGroup::whereKey($classGroupId)->first();
            if (! $classGroup || ! $classGroup->is_active) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class/cohort is inactive or invalid.',
                ]);
            }
            if ($programId !== null && (int) $classGroup->program_id !== $programId) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class group does not belong to the chosen program.',
                ]);
            }
            if ($programId === null && $classGroup->program_id) {
                $programId = (int) $classGroup->program_id;
            }
            if ((int) $classGroup->academic_year_id !== (int) $period->academic_year_id || (int) $classGroup->semester_id !== (int) $period->semester_id) {
                throw ValidationException::withMessages([
                    'class_group_id' => 'Selected class group belongs to a different academic year or semester than the exam period.',
                ]);
            }
        }

        $roomId = ! empty($data['room_id']) ? (int) $data['room_id'] : null;
        $venue = isset($data['venue']) && trim((string) $data['venue']) !== '' ? trim((string) $data['venue']) : null;
        $room = null;
        if ($roomId !== null) {
            $room = Room::whereKey($roomId)->lockForUpdate()->first();
            if (! $room || ! $room->is_active) {
                throw ValidationException::withMessages([
                    'room_id' => 'Selected examination room is inactive and cannot be scheduled.',
                ]);
            }
            if ($venue === null) {
                $venue = $room->name;
            }
        }

        $invigilatorId = ! empty($data['invigilator_id']) ? (int) $data['invigilator_id'] : null;
        if ($invigilatorId !== null) {
            $invigilator = TeacherProfile::whereKey($invigilatorId)->first();
            $invigilatorStatus = $invigilator?->status instanceof \BackedEnum
                ? strtolower((string) $invigilator->status->value)
                : strtolower((string) ($invigilator?->status ?? ''));
            if (! $invigilator || $invigilatorStatus !== 'active') {
                throw ValidationException::withMessages([
                    'invigilator_id' => 'Selected invigilator is inactive or unavailable.',
                ]);
            }
        }

        $status = (string) ($data['status'] ?? ExamPaperStatus::DRAFT->value);
        $requireSlot = $forceRequireSlot ?? in_array($status, [
            ExamPaperStatus::SCHEDULED->value,
            ExamPaperStatus::APPROVED->value,
            ExamPaperStatus::IN_PROGRESS->value,
        ], true);

        $examType = ExamType::tryFrom((string) ($data['exam_type'] ?? ExamType::END_OF_SEMESTER->value));
        if (! $examType) {
            throw ValidationException::withMessages([
                'exam_type' => 'Unsupported examination type.',
            ]);
        }

        $examDate = ! empty($data['exam_date']) ? Carbon::parse((string) $data['exam_date'])->format('Y-m-d') : null;
        $startTime = $this->normalizeTimeString($data['start_time'] ?? null);
        $endTime = $this->normalizeTimeString($data['end_time'] ?? null);
        $durationMinutes = isset($data['duration_minutes']) && $data['duration_minutes'] !== '' ? (int) $data['duration_minutes'] : null;

        if ($requireSlot) {
            if (! $examDate) {
                throw ValidationException::withMessages(['exam_date' => 'Examination date is required before scheduling or approving an exam.']);
            }
            if (! $startTime) {
                throw ValidationException::withMessages(['start_time' => 'Start time is required before scheduling or approving an exam.']);
            }
            if (! $endTime && ! $durationMinutes) {
                throw ValidationException::withMessages(['end_time' => 'End time or examination duration is required before scheduling.']);
            }
            if (! $roomId && ! $venue) {
                throw ValidationException::withMessages(['room_id' => 'An examination room or venue must be assigned before scheduling.']);
            }
        }

        if (($startTime !== null || $endTime !== null) && ! $examDate) {
            throw ValidationException::withMessages([
                'exam_date' => 'Examination date is required when start or end times are specified.',
            ]);
        }

        if ($endTime !== null && $startTime === null) {
            throw ValidationException::withMessages([
                'start_time' => 'Start time is required when end time is specified.',
            ]);
        }

        if ($startTime !== null && $endTime === null && $durationMinutes !== null) {
            $computedEnd = Carbon::createFromFormat('H:i:s', $startTime)->addMinutes($durationMinutes);
            if ($computedEnd->format('Y-m-d') !== Carbon::today()->format('Y-m-d')) {
                throw ValidationException::withMessages([
                    'duration_minutes' => 'Examination duration causes the exam to extend past midnight.',
                ]);
            }
            $endTime = $computedEnd->format('H:i:s');
        } elseif ($startTime !== null && $endTime === null) {
            throw ValidationException::withMessages([
                'end_time' => 'End time (or duration in minutes) is required when start time is provided.',
            ]);
        }

        if ($examDate !== null) {
            $periodStart = $period->start_date->format('Y-m-d');
            $periodEnd = $period->end_date->format('Y-m-d');
            if ($examDate < $periodStart || $examDate > $periodEnd) {
                throw ValidationException::withMessages([
                    'exam_date' => "Examination date ({$examDate}) must fall within the exam period ({$periodStart} to {$periodEnd}).",
                ]);
            }
        }

        if ($startTime !== null && $endTime !== null) {
            if ($endTime <= $startTime) {
                throw ValidationException::withMessages([
                    'end_time' => 'End time must be strictly after start time.',
                ]);
            }

            $diffMinutes = (int) round((strtotime("2000-01-01 {$endTime}") - strtotime("2000-01-01 {$startTime}")) / 60);
            if ($durationMinutes === null) {
                $durationMinutes = $diffMinutes;
            } elseif (abs($durationMinutes - $diffMinutes) > 1 && array_key_exists('end_time', $data) && array_key_exists('duration_minutes', $data)) {
                $durationMinutes = $diffMinutes;
            }
        }

        if ($status !== ExamPaperStatus::CANCELLED->value) {
            $this->assertNoDuplicateSchedule(
                $period->id,
                $unit->id,
                $examType->value,
                $classGroupId,
                $existingPaper?->id
            );

            if ($examDate !== null && $startTime !== null && $endTime !== null) {
                $this->assertNoTimeWindowConflicts(
                    $period,
                    $unit,
                    $classGroup,
                    $roomId,
                    $venue,
                    $invigilatorId,
                    $examDate,
                    $startTime,
                    $endTime,
                    $existingPaper?->id,
                    $examType->value
                );
            }
        }

        $refYear = $examDate ? substr($examDate, 0, 4) : $period->start_date->format('Y');
        $referenceNumber = ! empty($data['reference_number'])
            ? strtoupper(trim((string) $data['reference_number']))
            : ($existingPaper?->reference_number ?? $this->generateUniquePaperReference($refYear));

        $this->assertUniquePaperReference($referenceNumber, $existingPaper?->id);

        $title = isset($data['title']) && trim((string) $data['title']) !== ''
            ? trim((string) $data['title'])
            : "{$unit->code} - {$unit->name} ({$examType->label()})";

        $academicLevel = isset($data['academic_level']) && $data['academic_level'] !== '' && $data['academic_level'] !== null
            ? (int) $data['academic_level']
            : null;
        if ($academicLevel === null && $programId !== null) {
            $pivotLevel = DB::table('program_unit')
                ->where('program_id', $programId)
                ->where('unit_id', $unit->id)
                ->value('academic_year_level');
            if ($pivotLevel !== null) {
                $academicLevel = (int) $pivotLevel;
            }
        }

        return [
            'reference_number' => $referenceNumber,
            'title' => $title,
            'exam_period_id' => $period->id,
            'program_id' => $programId,
            'unit_id' => $unit->id,
            'academic_level' => $academicLevel,
            'class_group_id' => $classGroupId,
            'exam_type' => $examType->value,
            'exam_date' => $examDate,
            'start_time' => $startTime,
            'end_time' => $endTime,
            'duration_minutes' => $durationMinutes,
            'room_id' => $roomId,
            'venue' => $venue,
            'invigilator_id' => $invigilatorId,
            'max_score' => $data['max_score'],
            'weight' => $data['weight'],
            'instructions' => isset($data['instructions']) ? trim((string) $data['instructions']) : null,
            'status' => $status,
        ];
    }

    protected function assertNoDuplicateSchedule(
        int $examPeriodId,
        int $unitId,
        string $examType,
        ?int $classGroupId,
        ?int $excludeId = null
    ): void {
        $exists = ExamPaper::query()
            ->where('exam_period_id', $examPeriodId)
            ->where('unit_id', $unitId)
            ->where('exam_type', $examType)
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->when(
                $classGroupId !== null,
                fn ($q) => $q->where('class_group_id', $classGroupId),
                fn ($q) => $q->whereNull('class_group_id')
            )
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->lockForUpdate()
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'unit_id' => 'Duplicate schedule detected: an active examination paper already exists for this unit, examination type, and cohort in the selected period.',
            ]);
        }
    }

    protected function assertNoTimeWindowConflicts(
        ExamPeriod $period,
        Unit $unit,
        ?ClassGroup $classGroup,
        ?int $roomId,
        ?string $venue,
        ?int $invigilatorId,
        string $examDate,
        string $startTime,
        string $endTime,
        ?int $excludeId,
        ?string $examType = null
    ): void {
        $overlappingPapers = ExamPaper::with([
            'unit:id,code,name',
            'room:id,name',
            'classGroup:id,code,name',
            'examPeriod:id,academic_year_id,semester_id',
        ])
            ->whereDate('exam_date', $examDate)
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->whereNotNull('start_time')
            ->whereNotNull('end_time')
            ->where('start_time', '<', $endTime)
            ->where('end_time', '>', $startTime)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->lockForUpdate()
            ->get();

        // 1. Room / Venue overlap with other scheduled exam papers
        $normalizedVenue = $venue !== null ? mb_strtolower(trim($venue)) : null;
        foreach ($overlappingPapers as $other) {
            $otherStart = substr((string) $other->start_time, 0, 5);
            $otherEnd = substr((string) $other->end_time, 0, 5);
            $otherUnitCode = $other->unit?->code ?? "Unit #{$other->unit_id}";

            if ($roomId !== null && (int) $other->room_id === $roomId) {
                $roomName = $other->room?->name ?? "Room #{$roomId}";
                throw ValidationException::withMessages([
                    'room_id' => "Room conflict: {$roomName} is already booked for {$other->reference_number} ({$otherUnitCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                ]);
            }

            if ($normalizedVenue !== null && $other->venue !== null && mb_strtolower(trim((string) $other->venue)) === $normalizedVenue) {
                throw ValidationException::withMessages([
                    'room_id' => "Venue conflict: {$other->venue} is already booked for {$other->reference_number} ({$otherUnitCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                ]);
            }
        }

        // 1b. Room overlap with explicit 'exam' TimetableEntry in the same academic term & weekday
        if ($roomId !== null) {
            $dayOfWeek = Carbon::parse($examDate)->dayOfWeekIso;
            $timetableRoomConflict = TimetableEntry::where('room_id', $roomId)
                ->where('type', 'exam')
                ->where('day_of_week', $dayOfWeek)
                ->where('start_time', '<', $endTime)
                ->where('end_time', '>', $startTime)
                ->whereHas('teacherAssignment', function ($q) use ($period) {
                    $q->where('academic_year_id', $period->academic_year_id)
                        ->where('semester_id', $period->semester_id)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                })
                ->lockForUpdate()
                ->exists();

            if ($timetableRoomConflict) {
                throw ValidationException::withMessages([
                    'room_id' => "Room conflict: the selected room already has an exam slot on the institutional timetable at {$startTime}-{$endTime}.",
                ]);
            }
        }

        // 2. Teacher / Invigilator conflict
        $myTeacherIds = $this->resolvePaperTeacherIds($unit->id, $period->semester_id, $classGroup?->id, $invigilatorId);
        if ($myTeacherIds !== []) {
            foreach ($overlappingPapers as $other) {
                $otherTeacherIds = $this->resolvePaperTeacherIds(
                    $other->unit_id,
                    $other->examPeriod?->semester_id,
                    $other->class_group_id,
                    $other->invigilator_id
                );

                $clashingTeachers = array_values(array_intersect($myTeacherIds, $otherTeacherIds));
                if ($clashingTeachers !== []) {
                    $teacher = TeacherProfile::find($clashingTeachers[0]);
                    $teacherName = $teacher ? trim(($teacher->first_name ?? '').' '.($teacher->last_name ?? '')) : "Teacher #{$clashingTeachers[0]}";
                    $otherStart = substr((string) $other->start_time, 0, 5);
                    $otherEnd = substr((string) $other->end_time, 0, 5);
                    $otherUnitCode = $other->unit?->code ?? "Unit #{$other->unit_id}";

                    $errorKey = $invigilatorId && in_array($invigilatorId, $clashingTeachers, true)
                        ? 'invigilator_id'
                        : 'start_time';

                    throw ValidationException::withMessages([
                        $errorKey => "Teacher/invigilator conflict: {$teacherName} is already scheduled for {$other->reference_number} ({$otherUnitCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                    ]);
                }
            }
        }

        // 3. Cohort (ClassGroup) & Registered Student overlap
        $myStudentIds = $this->resolveAffectedStudentIds(
            $unit->id,
            $period->academic_year_id,
            $period->semester_id,
            $classGroup?->id,
            $examType,
            $period->id,
            $excludeId
        );
        foreach ($overlappingPapers as $other) {
            $otherStart = substr((string) $other->start_time, 0, 5);
            $otherEnd = substr((string) $other->end_time, 0, 5);
            $otherUnitCode = $other->unit?->code ?? "Unit #{$other->unit_id}";

            if ($classGroup !== null && (int) $other->class_group_id === (int) $classGroup->id) {
                throw ValidationException::withMessages([
                    'class_group_id' => "Cohort schedule conflict: {$classGroup->name} already has {$other->reference_number} ({$otherUnitCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                ]);
            }

            if ($myStudentIds !== [] && $other->examPeriod) {
                $otherIsRemedial = $other->typeEnum()->isRemedial();
                $myIsRemedial = in_array($examType, ['supplementary', 'special', 'retake'], true);
                $sameTerm = (int) $other->examPeriod->academic_year_id === (int) $period->academic_year_id
                    && (int) $other->examPeriod->semester_id === (int) $period->semester_id;

                if ($sameTerm || $myIsRemedial || $otherIsRemedial) {
                    $otherStudentIds = $this->resolveAffectedStudentIds(
                        (int) $other->unit_id,
                        (int) $other->examPeriod->academic_year_id,
                        (int) $other->examPeriod->semester_id,
                        $other->class_group_id ? (int) $other->class_group_id : null,
                        $other->typeEnum()->value,
                        (int) $other->exam_period_id,
                        (int) $other->id
                    );
                    $sharedStudents = array_intersect($myStudentIds, $otherStudentIds);

                    if ($sharedStudents !== []) {
                        $sharedCount = count($sharedStudents);
                        throw ValidationException::withMessages([
                            'start_time' => "Student/cohort conflict: {$sharedCount} enrolled student(s) are already scheduled for {$other->reference_number} ({$otherUnitCode}) on {$examDate} ({$otherStart}-{$otherEnd}).",
                        ]);
                    }
                }
            }
        }
    }

    /**
     * @return int[]
     */
    protected function resolvePaperTeacherIds(int $unitId, ?int $semesterId, ?int $classGroupId, ?int $invigilatorId): array
    {
        $assigned = TeacherAssignment::query()
            ->where('unit_id', $unitId)
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($classGroupId, fn ($q) => $q->where('class_group_id', $classGroupId))
            ->where('status', TeacherAssignmentStatus::ACTIVE->value)
            ->pluck('teacher_profile_id')
            ->all();

        if ($invigilatorId !== null) {
            $assigned[] = $invigilatorId;
        }

        return array_values(array_unique(array_map('intval', array_filter($assigned))));
    }

    /**
     * @return int[]
     */
    protected function resolveAffectedStudentIds(
        int $unitId,
        int $academicYearId,
        int $semesterId,
        ?int $classGroupId,
        ?string $examType = null,
        ?int $examPeriodId = null,
        ?int $examPaperId = null
    ): array {
        if (in_array($examType, ['supplementary', 'special', 'retake'], true)) {
            $approvedIds = SupplementarySpecialExam::query()
                ->where('unit_id', $unitId)
                ->where('exam_type', $examType)
                ->where('approval_status', 'approved')
                ->where(function ($q) use ($examPaperId, $examPeriodId) {
                    if ($examPaperId !== null) {
                        $q->where('exam_paper_id', $examPaperId)
                            ->orWhere(function ($sq) use ($examPeriodId) {
                                $sq->whereNull('exam_paper_id')
                                    ->when($examPeriodId !== null, fn ($pq) => $pq->where('exam_period_id', $examPeriodId));
                            });
                    } elseif ($examPeriodId !== null) {
                        $q->where('exam_period_id', $examPeriodId);
                    }
                })
                ->pluck('student_profile_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->all();

            if ($approvedIds === []) {
                return [];
            }

            return StudentProfile::query()
                ->where('status', 'active')
                ->whereIn('id', $approvedIds)
                ->when($classGroupId, function ($query, $classId) {
                    $query->whereHas('classes', function ($cq) use ($classId) {
                        $cq->where('classes.id', $classId)
                            ->where('class_student.status', 'active');
                    });
                })
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return StudentProfile::query()
            ->where('status', 'active')
            ->when($classGroupId, function ($query, $classId) {
                $query->whereHas('classes', function ($cq) use ($classId) {
                    $cq->where('classes.id', $classId)
                        ->where('class_student.status', 'active');
                });
            })
            ->whereHas('unitRegistrations', function ($query) use ($unitId, $academicYearId, $semesterId) {
                $query->where('academic_year_id', $academicYearId)
                    ->where('semester_id', $semesterId)
                    ->where('status', 'approved')
                    ->whereHas('items', function ($iq) use ($unitId) {
                        $iq->where('unit_id', $unitId)
                            ->where('status', 'enrolled');
                    });
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    protected function invalidateUnpublishedRemedialRevisions(ExamPaper $paper, string $reason, ?int $actorId = null): void
    {
        $staleRevisions = SupplementarySpecialExam::query()
            ->where('approval_status', 'approved')
            ->whereIn('revision_status', ['draft_calculated', 'approved'])
            ->where(function ($q) use ($paper) {
                $q->where('exam_paper_id', $paper->id)
                    ->orWhere(function ($sq) use ($paper) {
                        $sq->whereNull('exam_paper_id')
                            ->where('exam_period_id', $paper->exam_period_id)
                            ->where('unit_id', $paper->unit_id)
                            ->where('exam_type', $paper->typeEnum()->value);
                    });
            })
            ->lockForUpdate()
            ->get();

        foreach ($staleRevisions as $rev) {
            $oldStatus = $rev->revision_status;
            $rev->update([
                'revision_status' => 'pending_sitting',
                'revision_approved_by' => null,
                'revision_approved_at' => null,
                'revision_approval_notes' => null,
            ]);

            $this->auditService->log(
                'supplementary_revision_invalidated',
                $rev,
                ['revision_status' => $oldStatus],
                ['revision_status' => 'pending_sitting', 'reason' => $reason],
                "Invalidated unpublished remedial result revision #{$rev->id}: {$reason}"
            );
        }
    }

    protected function normalizeTimeString(mixed $value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $str = trim((string) $value);
        if (preg_match('/^\d{2}:\d{2}$/', $str)) {
            return "{$str}:00";
        }
        if (preg_match('/^\d{2}:\d{2}:\d{2}$/', $str)) {
            return $str;
        }

        throw ValidationException::withMessages([
            'start_time' => 'Invalid time format. Use HH:MM (24-hour).',
        ]);
    }

    protected function generateUniquePeriodCode(string $year): string
    {
        $prefix = "EXMP-{$year}-";
        $existingCodes = ExamPeriod::withTrashed()
            ->where('code', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('code');

        $maxSeq = 0;
        foreach ($existingCodes as $code) {
            if (preg_match('/-(\d+)$/', (string) $code, $m)) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }
        $nextSeq = max($maxSeq + 1, (int) (ExamPeriod::withTrashed()->max('id') ?? 0) + 1);

        return sprintf('%s%04d', $prefix, $nextSeq);
    }

    protected function generateUniquePaperReference(string $year): string
    {
        $prefix = "EXM-{$year}-";
        $existingRefs = ExamPaper::withTrashed()
            ->where('reference_number', 'like', "{$prefix}%")
            ->lockForUpdate()
            ->pluck('reference_number');

        $maxSeq = 0;
        foreach ($existingRefs as $ref) {
            if (preg_match('/-(\d+)$/', (string) $ref, $m)) {
                $maxSeq = max($maxSeq, (int) $m[1]);
            }
        }
        $nextSeq = max($maxSeq + 1, (int) (ExamPaper::withTrashed()->max('id') ?? 0) + 1);

        return sprintf('%s%06d', $prefix, $nextSeq);
    }

    protected function assertUniquePeriodCode(string $code, ?int $excludeId = null): void
    {
        $exists = ExamPeriod::withTrashed()
            ->where('code', $code)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'code' => "Exam period code '{$code}' is already in use.",
            ]);
        }
    }

    protected function assertUniquePaperReference(string $reference, ?int $excludeId = null): void
    {
        $exists = ExamPaper::withTrashed()
            ->where('reference_number', $reference)
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'reference_number' => "Examination reference '{$reference}' is already in use.",
            ]);
        }
    }
}
