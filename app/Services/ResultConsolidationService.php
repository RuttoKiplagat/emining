<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Enums\ResultApprovalStatus;
use App\Enums\StudentStatus;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\GradingScheme;
use App\Models\GradingSchemeRule;
use App\Models\Semester;
use App\Models\StudentProfile;
use App\Models\StudentSemesterSummary;
use App\Models\StudentUnitResult;
use App\Models\TeacherAssignment;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ResultConsolidationService
{
    public function __construct(protected ?AuditService $auditService = null) {}

    protected function audit(): AuditService
    {
        return $this->auditService ??= app(AuditService::class);
    }

    /**
     * Resolve effective institutional grading scheme (explicit ID -> program default -> global default).
     */
    public function resolveGradingScheme(?int $programId = null, ?int $gradingSchemeId = null): GradingScheme
    {
        if ($gradingSchemeId !== null) {
            $explicit = GradingScheme::with('rules')->whereKey($gradingSchemeId)->first();
            if (! $explicit || ! $explicit->is_active) {
                throw ValidationException::withMessages([
                    'grading_scheme_id' => 'Selected grading scheme is inactive or unavailable.',
                ]);
            }

            return $explicit;
        }

        if ($programId !== null) {
            $programDefault = GradingScheme::with('rules')
                ->where('is_active', true)
                ->where('program_id', $programId)
                ->orderByDesc('is_default')
                ->orderByDesc('id')
                ->first();

            if ($programDefault) {
                return $programDefault;
            }
        }

        $globalDefault = GradingScheme::with('rules')
            ->where('is_active', true)
            ->whereNull('program_id')
            ->where('is_default', true)
            ->orderByDesc('id')
            ->first();

        if (! $globalDefault) {
            $globalDefault = GradingScheme::with('rules')
                ->where('is_active', true)
                ->where('is_default', true)
                ->orderByDesc('id')
                ->first();
        }

        if (! $globalDefault) {
            throw ValidationException::withMessages([
                'grading_scheme_id' => 'No active default grading scheme is configured for result calculation.',
            ]);
        }

        return $globalDefault;
    }

    /**
     * Inspect unit/cohort calculation readiness, component locks, weights sum (100%), and candidate mark completeness.
     *
     * @return array<string, mixed>
     */
    public function checkUnitReadiness(
        int $unitId,
        int $semesterId,
        ?int $classGroupId = null,
        ?int $programId = null,
        ?int $gradingSchemeId = null
    ): array {
        $unit = Unit::findOrFail($unitId);
        $semester = Semester::with('academicYear')->findOrFail($semesterId);
        $scheme = $this->resolveGradingScheme($programId, $gradingSchemeId);

        $candidates = $this->getEligibleCalculationStudents($unitId, $semesterId, $classGroupId, $programId);

        // Unlocked coursework checks
        $assessmentsAll = Assessment::query()
            ->with('teacherAssignment.classGroup:id,code,name')
            ->whereHas('teacherAssignment', function ($q) use ($unitId, $semesterId, $classGroupId) {
                $q->where('unit_id', $unitId)
                    ->where('semester_id', $semesterId)
                    ->when($classGroupId, fn ($cq, $cid) => $cq->where('class_group_id', $cid));
            })
            ->get();

        $unlockedAssessments = $assessmentsAll->filter(fn (Assessment $a) => $this->assessmentStatus($a) !== 'locked')->values();

        // Regular exam paper checks (exclude supplementary, special & retake from primary consolidation; exclude cancelled)
        $papersAll = ExamPaper::query()
            ->with('marks')
            ->where('unit_id', $unitId)
            ->whereHas('examPeriod', fn ($q) => $q->where('semester_id', $semesterId))
            ->whereNotIn('exam_type', ['supplementary', 'special', 'retake'])
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->when($classGroupId, function ($q, $cid) {
                $q->where(fn ($sub) => $sub->whereNull('class_group_id')->orWhere('class_group_id', $cid));
            })
            ->get();

        $unlockedPapers = $papersAll->filter(fn (ExamPaper $p) => $p->statusEnum() !== ExamPaperStatus::LOCKED)->values();

        $unlockedMarks = collect();
        foreach ($papersAll as $paper) {
            if ($paper->statusEnum() === ExamPaperStatus::LOCKED) {
                foreach ($paper->marks as $mark) {
                    if (! $mark->trashed() && $mark->statusEnum() !== ExamMarkStatus::LOCKED) {
                        $unlockedMarks->push([
                            'exam_paper_id' => $paper->id,
                            'reference_number' => $paper->reference_number,
                            'student_profile_id' => $mark->student_profile_id,
                            'entry_status' => $mark->statusEnum()->value,
                        ]);
                    }
                }
            }
        }

        // Compute effective locked component weight breakdown
        $cohortWeightsValid = true;
        $weightSummary = $this->summarizeComponentWeights($assessmentsAll, $papersAll, $candidates, $classGroupId);
        $cohortWeightsValid = (bool) ($weightSummary['weights_valid'] ?? false);

        $existingResults = StudentUnitResult::query()
            ->where('unit_id', $unitId)
            ->where('semester_id', $semesterId)
            ->whereIn('student_profile_id', $candidates->pluck('id')->all() ?: [0])
            ->get()
            ->keyBy('student_profile_id');

        $stats = [
            'eligible_candidates' => $candidates->count(),
            'complete_candidates' => 0,
            'incomplete_candidates' => 0,
            'absent_candidates' => 0,
            'withheld_candidates' => 0,
            'locked_results_count' => 0,
            'draft_results_count' => 0,
        ];

        $previewCandidates = [];
        foreach ($candidates as $student) {
            $components = $this->resolveStudentComponents($student->id, $unitId, $semesterId);
            $hasMissing = false;
            $hasAbsent = false;
            $hasIrregularity = false;

            foreach ($components['assessments'] as $a) {
                if (! $components['assessment_scores']->has($a->id)) {
                    $hasMissing = true;
                }
            }
            foreach ($components['exam_papers'] as $p) {
                $m = $components['exam_marks']->get($p->id);
                if (! $m) {
                    $hasMissing = true;
                } else {
                    if ($m->is_absent) {
                        $hasAbsent = true;
                    } elseif ($m->score === null) {
                        $hasMissing = true;
                    }
                    if ($m->irregularity_reported) {
                        $hasIrregularity = true;
                    }
                }
            }

            if ($hasIrregularity) {
                $stats['withheld_candidates']++;
                $flag = 'withheld';
            } elseif ($hasAbsent) {
                $stats['absent_candidates']++;
                $flag = 'absent';
            } elseif ($hasMissing) {
                $stats['incomplete_candidates']++;
                $flag = 'incomplete';
            } else {
                $stats['complete_candidates']++;
                $flag = 'complete';
            }

            /** @var StudentUnitResult|null $existing */
            $existing = $existingResults->get($student->id);
            $isExistingLocked = $existing && ($existing->is_published || in_array($existing->result_status, ['approved', 'published', 'frozen'], true));
            if ($isExistingLocked) {
                $stats['locked_results_count']++;
            } elseif ($existing) {
                $stats['draft_results_count']++;
            }

            $previewCandidates[] = [
                'student_profile_id' => $student->id,
                'admission_number' => $student->admission_number,
                'full_name' => trim("{$student->first_name} {$student->last_name}"),
                'readiness_flag' => $flag,
                'existing_result' => $existing ? [
                    'id' => $existing->id,
                    'total_score' => (string) $existing->total_score,
                    'grade' => $existing->grade,
                    'result_status' => $existing->result_status,
                    'is_published' => (bool) $existing->is_published,
                    'calculated_at' => $existing->calculated_at?->toIso8601String(),
                ] : null,
            ];
        }

        $blockers = [];
        if ($candidates->isEmpty()) {
            $blockers[] = [
                'code' => 'no_eligible_students',
                'message' => 'No eligible students with approved unit registrations or marks found for this scope.',
            ];
        }
        if ($unlockedAssessments->isNotEmpty()) {
            $titles = $unlockedAssessments->pluck('title')->take(5)->implode(', ');
            $blockers[] = [
                'code' => 'unlocked_assessments',
                'message' => sprintf('%d assessment component(s) are not locked yet (%s).', $unlockedAssessments->count(), $titles),
            ];
        }
        if ($unlockedPapers->isNotEmpty()) {
            $refs = $unlockedPapers->pluck('reference_number')->take(5)->implode(', ');
            $blockers[] = [
                'code' => 'unlocked_papers',
                'message' => sprintf('%d examination paper(s) must have verified and locked marks first (%s).', $unlockedPapers->count(), $refs),
            ];
        }
        if ($unlockedMarks->isNotEmpty()) {
            $blockers[] = [
                'code' => 'unlocked_marks',
                'message' => sprintf('%d individual examination mark record(s) are still in draft/submitted state.', $unlockedMarks->count()),
            ];
        }
        if (! $cohortWeightsValid) {
            $blockers[] = [
                'code' => 'invalid_weights',
                'message' => sprintf(
                    'Total component weights must equal 100.00%% (currently %.2f%% coursework + %.2f%% exam = %.2f%%).',
                    $weightSummary['coursework_weight'],
                    $weightSummary['exam_weight'],
                    $weightSummary['total_weight']
                ),
            ];
        }
        if ($scheme->rules->isEmpty()) {
            $blockers[] = [
                'code' => 'missing_rules',
                'message' => "Grading scheme '{$scheme->name}' has no grade band rules configured.",
            ];
        }

        $warnings = [];
        if ($stats['incomplete_candidates'] > 0) {
            $warnings[] = "{$stats['incomplete_candidates']} candidate(s) are missing coursework/exam marks and will be marked Incomplete (INC).";
        }
        if ($stats['absent_candidates'] > 0) {
            $warnings[] = "{$stats['absent_candidates']} candidate(s) were marked Absent (INC).";
        }
        if ($stats['withheld_candidates'] > 0) {
            $warnings[] = "{$stats['withheld_candidates']} candidate(s) have exam irregularities flagged and will be marked Withheld (WH).";
        }

        return [
            'unit' => ['id' => $unit->id, 'code' => $unit->code, 'name' => $unit->name, 'credit_hours' => $unit->credit_hours],
            'semester' => [
                'id' => $semester->id,
                'code' => $semester->code,
                'name' => $semester->name,
                'academic_year' => $semester->academicYear?->name,
            ],
            'grading_scheme' => [
                'id' => $scheme->id,
                'name' => $scheme->name,
                'min_exam_pass_percentage' => $scheme->min_exam_pass_percentage !== null ? (float) $scheme->min_exam_pass_percentage : null,
                'rounding_decimals' => (int) ($scheme->rounding_decimals ?? 2),
                'rules_count' => $scheme->rules->count(),
            ],
            'weights' => $weightSummary,
            'stats' => $stats,
            'ready_to_calculate' => $blockers === [],
            'blockers' => $blockers,
            'warnings' => $warnings,
            'candidates' => $previewCandidates,
        ];
    }

    /**
     * Consolidate results for a single student, unit, and semester cleanly and idempotently.
     */
    public function processUnitResult(
        int $studentId,
        int $unitId,
        int $semesterId,
        GradingScheme $scheme,
        ?bool $overrideLock = null,
        ?int $actorId = null,
        ?string $batchRef = null
    ): ?StudentUnitResult {
        return DB::transaction(function () use ($studentId, $unitId, $semesterId, $scheme, $overrideLock, $actorId, $batchRef) {
            $unit = Unit::findOrFail($unitId);
            Semester::findOrFail($semesterId);
            $scheme->loadMissing('rules');

            if (! $scheme->is_active) {
                throw ValidationException::withMessages([
                    'grading_scheme_id' => "Grading scheme '{$scheme->name}' is inactive and cannot be used.",
                ]);
            }
            if ($scheme->rules->isEmpty()) {
                throw ValidationException::withMessages([
                    'grading_scheme_id' => "Grading scheme '{$scheme->name}' contains no grade band rules.",
                ]);
            }

            $components = $this->resolveStudentComponents($studentId, $unitId, $semesterId);
            /** @var Collection<int, Assessment> $assessments */
            $assessments = $components['assessments'];
            /** @var Collection<int, AssessmentScore> $scoresByAssessment */
            $scoresByAssessment = $components['assessment_scores'];
            /** @var Collection<int, ExamPaper> $examPapers */
            $examPapers = $components['exam_papers'];
            /** @var Collection<int, ExamMark> $marksByPaper */
            $marksByPaper = $components['exam_marks'];

            // Guard against unlocked assessment components scoped to this student
            foreach ($assessments as $assessment) {
                if ($this->assessmentStatus($assessment) !== 'locked') {
                    throw ValidationException::withMessages([
                        'assessments' => "Assessment '{$assessment->title}' must be locked before results can be calculated.",
                    ]);
                }
            }

            // Guard against unlocked examination papers & marks scoped to this student
            foreach ($examPapers as $paper) {
                if ($paper->statusEnum() !== ExamPaperStatus::LOCKED) {
                    throw ValidationException::withMessages([
                        'exam_papers' => "Examination paper '{$paper->reference_number}' must be locked before results can be calculated.",
                    ]);
                }
                $m = $marksByPaper->get($paper->id);
                if ($m && $m->statusEnum() !== ExamMarkStatus::LOCKED) {
                    throw ValidationException::withMessages([
                        'exam_marks' => "Examination mark for student {$studentId} on '{$paper->reference_number}' must be locked before calculation.",
                    ]);
                }
            }

            $courseworkWeight = round((float) $assessments->sum('weight'), 2);
            $examWeight = round((float) $examPapers->sum('weight'), 2);
            $totalWeight = round($courseworkWeight + $examWeight, 2);

            if ($totalWeight <= 0 || abs($totalWeight - 100.0) > 0.01) {
                throw ValidationException::withMessages([
                    'weights' => sprintf(
                        'Total component weights (coursework %.2f%% + exam %.2f%% = %.2f%%) must equal 100.00%% before calculation.',
                        $courseworkWeight,
                        $examWeight,
                        $totalWeight
                    ),
                ]);
            }

            $courseworkScoreRaw = 0.0;
            $missingCoursework = false;
            foreach ($assessments as $assessment) {
                $scoreRecord = $scoresByAssessment->get($assessment->id);
                if (! $scoreRecord) {
                    $missingCoursework = true;

                    continue;
                }
                if ((float) $assessment->max_score > 0) {
                    $percentage = ((float) $scoreRecord->score / (float) $assessment->max_score) * 100.0;
                    $contribution = ($percentage * (float) $assessment->weight) / 100.0;
                    $courseworkScoreRaw += $contribution;
                }
            }

            $examScoreRaw = 0.0;
            $missingExam = false;
            $isAbsent = false;
            $hasIrregularity = false;

            foreach ($examPapers as $paper) {
                $markRecord = $marksByPaper->get($paper->id);
                if (! $markRecord) {
                    $missingExam = true;

                    continue;
                }
                if ($markRecord->irregularity_reported) {
                    $hasIrregularity = true;
                }
                if ($markRecord->is_absent) {
                    $isAbsent = true;
                } elseif ($markRecord->score === null) {
                    $missingExam = true;
                } elseif ((float) $paper->max_score > 0) {
                    $percentage = ((float) $markRecord->score / (float) $paper->max_score) * 100.0;
                    $contribution = ($percentage * (float) $paper->weight) / 100.0;
                    $examScoreRaw += $contribution;
                }
            }

            // A2 Policy: Standard Half-Up rounding (default 2 decimals) before grade matching
            $decimals = max(0, min(2, (int) ($scheme->rounding_decimals ?? 2)));
            $courseworkScore = round($courseworkScoreRaw, $decimals, PHP_ROUND_HALF_UP);
            $examScore = round($examScoreRaw, $decimals, PHP_ROUND_HALF_UP);
            $totalScore = round($courseworkScore + $examScore, $decimals, PHP_ROUND_HALF_UP);
            $examPercentage = $examWeight > 0
                ? round(($examScore / $examWeight) * 100.0, 2, PHP_ROUND_HALF_UP)
                : null;

            // 3. Classify Outcome
            $grade = null;
            $gradePoint = 0.0;
            $remarks = null;

            if ($hasIrregularity) {
                $resultStatus = 'withheld';
                $grade = 'WH';
                $remarks = 'Result withheld pending examination irregularity review.';
            } elseif ($isAbsent) {
                $resultStatus = 'absent';
                $grade = 'INC';
                $remarks = 'Candidate marked absent from examination.';
            } elseif ($missingCoursework || $missingExam) {
                $resultStatus = 'incomplete';
                $grade = 'INC';
                $remarks = 'Incomplete assessment or examination component marks.';
            } else {
                /** @var GradingSchemeRule|null $rule */
                $rule = $scheme->rules->first(function (GradingSchemeRule $r) use ($totalScore) {
                    return $totalScore >= ((float) $r->min_score - 0.0001)
                        && $totalScore <= ((float) $r->max_score + 0.0001);
                });

                if (! $rule) {
                    throw ValidationException::withMessages([
                        'grading_scheme' => sprintf(
                            "Calculated score %.2f falls outside defined ranges in grading scheme '%s'.",
                            $totalScore,
                            $scheme->name
                        ),
                    ]);
                }

                // A4 Policy: Additional Minimum Final-Exam Pass Threshold (e.g. >= 40% of exam component)
                $minExamPct = $scheme->min_exam_pass_percentage !== null ? (float) $scheme->min_exam_pass_percentage : 0.0;
                $failedExamHurdle = $minExamPct > 0.0
                    && $examWeight > 0
                    && $examPercentage !== null
                    && ($examPercentage + 0.0001) < $minExamPct;

                if ($failedExamHurdle) {
                    /** @var GradingSchemeRule|null $failRule */
                    $failRule = $scheme->rules->where('is_passing', false)->sortBy('min_score')->first();
                    $grade = $failRule?->grade ?? 'F';
                    $gradePoint = $failRule ? (float) $failRule->grade_point : 0.0;
                    $resultStatus = 'fail';
                    $remarks = sprintf(
                        'Failed minimum examination component threshold (%.2f%% < %.2f%%).',
                        $examPercentage,
                        $minExamPct
                    );
                } else {
                    $grade = $rule->grade;
                    $gradePoint = (float) $rule->grade_point;
                    $resultStatus = $rule->is_passing ? 'pass' : 'fail';
                    $remarks = $rule->classification ?: ($rule->is_passing ? 'Pass' : 'Fail');
                }
            }

            $creditHours = (float) ($unit->credit_hours ?? 0);
            $creditPoints = round($gradePoint * $creditHours, 2, PHP_ROUND_HALF_UP);

            // 4. Persist Idempotently Under Lock (Stage 8.3 ALWAYS keeps is_published = false!)
            $unitResult = StudentUnitResult::withTrashed()->where([
                'student_profile_id' => $studentId,
                'unit_id' => $unitId,
                'semester_id' => $semesterId,
            ])->lockForUpdate()->first();

            if ($unitResult && $unitResult->trashed()) {
                $unitResult->restore();
            }

            if (! $unitResult) {
                $unitResult = new StudentUnitResult([
                    'student_profile_id' => $studentId,
                    'unit_id' => $unitId,
                    'semester_id' => $semesterId,
                    'is_published' => false,
                ]);
            }

            $canOverride = $overrideLock ?? (bool) request()->user()?->hasPermission('results.override_lock');

            $isFrozenSummary = StudentSemesterSummary::query()
                ->where('student_profile_id', $studentId)
                ->where('semester_id', $semesterId)
                ->where('is_frozen_transcript', true)
                ->exists();

            if ($isFrozenSummary) {
                throw ValidationException::withMessages([
                    'frozen_transcript' => 'Semester transcript is officially frozen for this student. Unfreeze the transcript first before recalculating results.',
                ]);
            }

            if ($unitResult->is_published) {
                throw ValidationException::withMessages([
                    'result_lock' => 'Published results are locked against silent recalculation. Withdraw published results first for controlled correction.',
                ]);
            }

            if ((in_array($unitResult->result_status, ['approved', 'published', 'frozen'], true) || $unitResult->approval_status === ResultApprovalStatus::APPROVED->value) && ! $canOverride) {
                throw ValidationException::withMessages([
                    'result_lock' => 'Approved or frozen results cannot be recalculated without override permission.',
                ]);
            }

            $effectiveActorId = $actorId ?? (auth()->id() ? (int) auth()->id() : null);

            $unitResult->grading_scheme_id = $scheme->id;
            $unitResult->coursework_score = $courseworkScore;
            $unitResult->exam_score = $examScore;
            $unitResult->exam_percentage = $examPercentage;
            $unitResult->total_score = $totalScore;
            $unitResult->grade = $grade;
            $unitResult->grade_point = $gradePoint;
            $unitResult->credit_hours = $creditHours;
            $unitResult->credit_points = $creditPoints;
            $unitResult->result_status = $resultStatus;
            $unitResult->approval_status = ResultApprovalStatus::DRAFT->value;
            $unitResult->remarks = $remarks;
            $unitResult->is_published = false;
            $unitResult->approved_by = null;
            $unitResult->approved_at = null;
            $unitResult->approval_notes = null;
            $unitResult->rejected_by = null;
            $unitResult->rejected_at = null;
            $unitResult->rejection_reason = null;
            $unitResult->processing_batch_ref = $batchRef ?? ($unitResult->processing_batch_ref ?: $this->generateBatchRef($unitId, $semesterId));
            $unitResult->calculated_by = $effectiveActorId;
            $unitResult->calculated_at = now();
            $unitResult->calculation_metadata = [
                'scheme_id' => $scheme->id,
                'scheme_name' => $scheme->name,
                'assessment_ids' => $assessments->pluck('id')->values()->all(),
                'exam_paper_ids' => $examPapers->pluck('id')->values()->all(),
                'coursework_weight' => $courseworkWeight,
                'exam_weight' => $examWeight,
                'min_exam_pass_percentage' => $scheme->min_exam_pass_percentage !== null ? (float) $scheme->min_exam_pass_percentage : null,
                'rounding_decimals' => $decimals,
            ];
            $unitResult->save();

            return $unitResult->fresh(['unit', 'semester.academicYear', 'gradingScheme', 'calculator:id,name,username', 'approver:id,name,username', 'rejector:id,name,username', 'publisher:id,name,username']);
        });
    }

    /**
     * Batch calculate draft results and semester GPA summaries for all eligible candidates in a unit sitting.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function calculateBatchResults(array $params, int $actorId, bool $overrideLock = false): array
    {
        $semesterId = (int) $params['semester_id'];
        $unitId = (int) $params['unit_id'];
        $classGroupId = ! empty($params['class_group_id']) ? (int) $params['class_group_id'] : null;
        $programId = ! empty($params['program_id']) ? (int) $params['program_id'] : null;
        $gradingSchemeId = ! empty($params['grading_scheme_id']) ? (int) $params['grading_scheme_id'] : null;

        return DB::transaction(function () use ($semesterId, $unitId, $classGroupId, $programId, $gradingSchemeId, $params, $actorId, $overrideLock) {
            $readiness = $this->checkUnitReadiness($unitId, $semesterId, $classGroupId, $programId, $gradingSchemeId);
            if (! $readiness['ready_to_calculate']) {
                $messages = array_column($readiness['blockers'], 'message');
                throw ValidationException::withMessages([
                    'readiness' => implode(' ', $messages) ?: 'Unit is not ready for result calculation.',
                ]);
            }

            $scheme = $this->resolveGradingScheme($programId, $gradingSchemeId);

            $candidateIds = collect($readiness['candidates'])->pluck('student_profile_id')->map(fn ($id) => (int) $id);
            if (! empty($params['student_ids']) && is_array($params['student_ids'])) {
                $requested = array_map('intval', $params['student_ids']);
                $candidateIds = $candidateIds->filter(fn (int $id) => in_array($id, $requested, true))->values();
            }

            if ($candidateIds->isEmpty()) {
                throw ValidationException::withMessages([
                    'student_ids' => 'No matching eligible candidates found for calculation.',
                ]);
            }

            $batchRef = $this->generateBatchRef($unitId, $semesterId);
            $calculated = [];
            $statusBreakdown = ['pass' => 0, 'fail' => 0, 'absent' => 0, 'incomplete' => 0, 'withheld' => 0];

            foreach ($candidateIds as $studentId) {
                $res = $this->processUnitResult($studentId, $unitId, $semesterId, $scheme, $overrideLock, $actorId, $batchRef);
                $this->calculateSemesterSummary($studentId, $semesterId, $overrideLock);

                if ($res) {
                    $calculated[] = $res;
                    $st = (string) $res->result_status;
                    $statusBreakdown[$st] = ($statusBreakdown[$st] ?? 0) + 1;
                }
            }

            $unit = Unit::find($unitId);
            $this->audit()->log(
                'results_calculated_batch',
                $unit,
                null,
                [
                    'unit_id' => $unitId,
                    'semester_id' => $semesterId,
                    'class_group_id' => $classGroupId,
                    'grading_scheme_id' => $scheme->id,
                    'batch_ref' => $batchRef,
                    'processed_count' => count($calculated),
                    'breakdown' => $statusBreakdown,
                ],
                sprintf(
                    'Calculated Stage 8.3/8.4 draft results [%s] for %d student(s) in %s (Semester #%d) using %s',
                    $batchRef,
                    count($calculated),
                    $unit?->code ?? "Unit #{$unitId}",
                    $semesterId,
                    $scheme->name
                )
            );

            return [
                'batch_ref' => $batchRef,
                'processed_count' => count($calculated),
                'breakdown' => $statusBreakdown,
                'grading_scheme' => $readiness['grading_scheme'],
                'results' => $calculated,
            ];
        });
    }

    /**
     * Build shared scoped query for listing, reviewing, approving, rejecting, publishing, or withdrawing results.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function buildFilteredResultsQuery(array $filters = []): Builder
    {
        $query = StudentUnitResult::query();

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
        if (! empty($filters['result_status']) && $filters['result_status'] !== 'all') {
            $query->where('result_status', $filters['result_status']);
        }
        if (! empty($filters['approval_status']) && $filters['approval_status'] !== 'all') {
            $query->where('approval_status', $filters['approval_status']);
        }
        if (array_key_exists('is_published', $filters) && $filters['is_published'] !== null && $filters['is_published'] !== '' && $filters['is_published'] !== 'all') {
            $val = $filters['is_published'];
            $boolVal = is_bool($val)
                ? $val
                : in_array(strtolower((string) $val), ['1', 'true', 'yes', 'published'], true);
            $query->where('is_published', $boolVal);
        }
        if (! empty($filters['processing_batch_ref'])) {
            $query->where('processing_batch_ref', trim((string) $filters['processing_batch_ref']));
        }
        if (! empty($filters['student_ids']) && is_array($filters['student_ids'])) {
            $studentIds = array_values(array_filter(array_map('intval', $filters['student_ids'])));
            if ($studentIds !== []) {
                $query->whereIn('student_profile_id', $studentIds);
            }
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->whereHas('studentProfile', function ($spq) use ($term) {
                $spq->where('admission_number', 'like', "%{$term}%")
                    ->orWhere('first_name', 'like', "%{$term}%")
                    ->orWhere('last_name', 'like', "%{$term}%");
            });
        }

        return $query;
    }

    protected function generateBatchRef(int $unitId, int $semesterId): string
    {
        return sprintf('RES-%s-U%dS%d-%s', now()->format('Ymd'), $unitId, $semesterId, strtoupper(Str::random(4)));
    }

    /**
     * Assert that calculated results in scope contain no incomplete outcomes and no unlocked assessment/exam components.
     *
     * @param  Collection<int, StudentUnitResult>  $results
     * @return list<string>
     */
    protected function collectGovernanceBlockers(Collection $results, ?int $classGroupId = null): array
    {
        $blockers = [];

        $incompleteCount = $results->where('result_status', 'incomplete')->count();
        if ($incompleteCount > 0) {
            $blockers[] = sprintf('%d candidate result(s) remain incomplete pending missing coursework or exam scores.', $incompleteCount);
        }

        $unitSemesterPairs = $results
            ->map(fn (StudentUnitResult $r) => ['unit_id' => (int) $r->unit_id, 'semester_id' => (int) $r->semester_id])
            ->unique(fn ($p) => $p['unit_id'].':'.$p['semester_id'])
            ->values();

        foreach ($unitSemesterPairs as $pair) {
            $unitId = $pair['unit_id'];
            $semesterId = $pair['semester_id'];
            $groupRows = $results->where('unit_id', $unitId)->where('semester_id', $semesterId);

            $recordedPaperIds = $groupRows
                ->flatMap(fn (StudentUnitResult $r) => $r->calculation_metadata['exam_paper_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->filter()
                ->values();

            $recordedAssessmentIds = $groupRows
                ->flatMap(fn (StudentUnitResult $r) => $r->calculation_metadata['assessment_ids'] ?? [])
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->filter()
                ->values();

            // Check any primary exam paper referenced in metadata OR matching unit+semester (excluding cancelled and remedial papers)
            $papersQuery = ExamPaper::query()
                ->where('unit_id', $unitId)
                ->whereNotIn('exam_type', ['supplementary', 'special', 'retake'])
                ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
                ->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $semesterId))
                ->when($classGroupId, fn ($q, $cid) => $q->where(fn ($cq) => $cq->where('class_group_id', $cid)->orWhereNull('class_group_id')))
                ->when($recordedPaperIds->isNotEmpty(), fn ($q) => $q->where(fn ($sub) => $sub->whereIn('id', $recordedPaperIds)->orWhere('status', '!=', ExamPaperStatus::LOCKED->value)));

            $unlockedPapers = $papersQuery->get(['id', 'reference_number', 'status'])
                ->filter(fn (ExamPaper $p) => $p->statusEnum() !== ExamPaperStatus::LOCKED);

            if ($unlockedPapers->isNotEmpty()) {
                $refs = $unlockedPapers->pluck('reference_number')->implode(', ');
                $blockers[] = "Examination paper(s) [{$refs}] must be locked before approval or publication.";
            }

            if ($recordedPaperIds->isNotEmpty()) {
                $studentIds = $groupRows->pluck('student_profile_id')->map(fn ($id) => (int) $id)->unique()->all();
                $unlockedMarksCount = ExamMark::query()
                    ->whereIn('exam_paper_id', $recordedPaperIds)
                    ->whereIn('student_profile_id', $studentIds)
                    ->where('entry_status', '!=', ExamMarkStatus::LOCKED->value)
                    ->count();

                if ($unlockedMarksCount > 0) {
                    $blockers[] = sprintf('%d recorded examination mark(s) are unlocked or reopened; lock and recalculate before approval/publication.', $unlockedMarksCount);
                }
            }

            if ($recordedAssessmentIds->isNotEmpty()) {
                $unlockedAssessments = Assessment::query()
                    ->whereIn('id', $recordedAssessmentIds)
                    ->where('status', '!=', 'locked')
                    ->pluck('title');

                if ($unlockedAssessments->isNotEmpty()) {
                    $blockers[] = 'Coursework assessment(s) ['.$unlockedAssessments->implode(', ').'] are not locked.';
                }
            } else {
                $unlockedAssessments = Assessment::query()
                    ->whereHas('teacherAssignment', fn ($aq) => $aq->where('unit_id', $unitId)->where('semester_id', $semesterId)->where('status', 'active'))
                    ->where('status', '!=', 'locked')
                    ->pluck('title');

                if ($unlockedAssessments->isNotEmpty()) {
                    $blockers[] = 'Coursework assessment(s) ['.$unlockedAssessments->implode(', ').'] are not locked.';
                }
            }
        }

        return array_values(array_unique($blockers));
    }

    /**
     * Validate scope filters are provided for mutation endpoints.
     *
     * @param  array<string, mixed>  $filters
     */
    protected function assertGovernanceScopeProvided(array $filters): void
    {
        $hasScope = ! empty($filters['semester_id'])
            || ! empty($filters['unit_id'])
            || ! empty($filters['program_id'])
            || ! empty($filters['class_group_id'])
            || ! empty($filters['processing_batch_ref'])
            || (! empty($filters['student_ids']) && is_array($filters['student_ids']));

        if (! $hasScope) {
            throw ValidationException::withMessages([
                'scope' => 'Select at least a semester, unit, program, cohort, batch reference, or student subset before performing approval/publication actions.',
            ]);
        }
    }

    /**
     * Build review, approval, publication, and completeness KPI summary for the current filters.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getReviewSummary(array $filters = []): array
    {
        $rows = $this->buildFilteredResultsQuery($filters)->get([
            'id',
            'student_profile_id',
            'unit_id',
            'semester_id',
            'result_status',
            'approval_status',
            'is_published',
            'processing_batch_ref',
            'calculation_metadata',
        ]);

        $outcomeBreakdown = [
            'pass' => $rows->where('result_status', 'pass')->count(),
            'fail' => $rows->where('result_status', 'fail')->count(),
            'absent' => $rows->where('result_status', 'absent')->count(),
            'incomplete' => $rows->where('result_status', 'incomplete')->count(),
            'withheld' => $rows->where('result_status', 'withheld')->count(),
        ];

        $approvalBreakdown = [
            'draft' => $rows->where('approval_status', ResultApprovalStatus::DRAFT->value)->count(),
            'approved' => $rows->where('approval_status', ResultApprovalStatus::APPROVED->value)->count(),
            'rejected' => $rows->where('approval_status', ResultApprovalStatus::REJECTED->value)->count(),
        ];

        $publishedCount = $rows->where('is_published', true)->count();
        $unpublishedRows = $rows->where('is_published', false);
        $approvedUnpublishedAll = $unpublishedRows->where('approval_status', ResultApprovalStatus::APPROVED->value);
        $withheldApprovedUnpublished = $approvedUnpublishedAll->where('result_status', 'withheld')->count();
        $publishableCount = $approvedUnpublishedAll->where('result_status', '!=', 'withheld')->count();
        $unapprovedUnpublishedCount = $unpublishedRows->where('approval_status', '!=', ResultApprovalStatus::APPROVED->value)->count();

        $classGroupId = ! empty($filters['class_group_id']) ? (int) $filters['class_group_id'] : null;
        $blockers = $unpublishedRows->isNotEmpty()
            ? $this->collectGovernanceBlockers($unpublishedRows, $classGroupId)
            : [];

        $warnings = $blockers;
        if ($withheldApprovedUnpublished > 0) {
            $warnings[] = sprintf('%d withheld irregularity record(s) will remain held back during student publication.', $withheldApprovedUnpublished);
        }
        if ($unapprovedUnpublishedCount > 0) {
            $warnings[] = sprintf('%d unpublished result(s) await approval before publication.', $unapprovedUnpublishedCount);
        }

        $batches = $rows->pluck('processing_batch_ref')
            ->filter()
            ->unique()
            ->values()
            ->take(25)
            ->all();

        $publishedPairs = $rows->where('is_published', true)
            ->map(fn (StudentUnitResult $r) => ['student_profile_id' => (int) $r->student_profile_id, 'semester_id' => (int) $r->semester_id])
            ->unique(fn (array $p) => $p['student_profile_id'].':'.$p['semester_id'])
            ->values();

        $frozenSummariesCount = 0;
        $freezableSummariesCount = 0;
        $frozenPairKeys = [];

        if ($publishedPairs->isNotEmpty()) {
            $pairStudentIds = $publishedPairs->pluck('student_profile_id')->unique()->all();
            $pairSemesterIds = $publishedPairs->pluck('semester_id')->unique()->all();

            $summariesMap = StudentSemesterSummary::query()
                ->whereIn('student_profile_id', $pairStudentIds)
                ->whereIn('semester_id', $pairSemesterIds)
                ->get(['student_profile_id', 'semester_id', 'is_frozen_transcript'])
                ->keyBy(fn (StudentSemesterSummary $s) => $s->student_profile_id.':'.$s->semester_id);

            $semesterUnpublishedPairs = StudentUnitResult::query()
                ->whereIn('student_profile_id', $pairStudentIds)
                ->whereIn('semester_id', $pairSemesterIds)
                ->where(function ($q) {
                    $q->where('result_status', 'incomplete')
                        ->orWhere(function ($sq) {
                            $sq->where('is_published', false)
                                ->where('result_status', '!=', 'withheld');
                        });
                })
                ->get(['student_profile_id', 'semester_id'])
                ->map(fn (StudentUnitResult $r) => $r->student_profile_id.':'.$r->semester_id)
                ->unique()
                ->all();
            $dirtyPairLookup = array_flip($semesterUnpublishedPairs);

            foreach ($publishedPairs as $pair) {
                $key = $pair['student_profile_id'].':'.$pair['semester_id'];
                $sum = $summariesMap->get($key);
                if ($sum && $sum->is_frozen_transcript) {
                    $frozenSummariesCount++;
                    $frozenPairKeys[$key] = true;
                } elseif (! isset($dirtyPairLookup[$key])) {
                    $freezableSummariesCount++;
                }
            }
        }

        $unfrozenPublishedRowsCount = $rows->where('is_published', true)
            ->filter(fn (StudentUnitResult $r) => ! isset($frozenPairKeys[$r->student_profile_id.':'.$r->semester_id]))
            ->count();

        if ($frozenSummariesCount > 0) {
            $warnings[] = sprintf('%d student semester transcript(s) in scope are FROZEN. Unfreeze required before withdrawing or modifying results.', $frozenSummariesCount);
        }

        return [
            'total_count' => $rows->count(),
            'outcome_breakdown' => $outcomeBreakdown,
            'approval_breakdown' => $approvalBreakdown,
            'published_count' => $publishedCount,
            'unpublished_count' => $unpublishedRows->count(),
            'approved_unpublished_count' => $publishableCount,
            'withheld_approved_unpublished_count' => $withheldApprovedUnpublished,
            'unapproved_unpublished_count' => $unapprovedUnpublishedCount,
            'frozen_summaries_count' => $frozenSummariesCount,
            'freezable_summaries_count' => $freezableSummariesCount,
            'can_approve' => $unapprovedUnpublishedCount > 0 && empty($blockers),
            'can_reject' => $unpublishedRows->isNotEmpty(),
            'can_publish' => $publishableCount > 0 && $unapprovedUnpublishedCount === 0 && empty($blockers),
            'can_withdraw' => $unfrozenPublishedRowsCount > 0,
            'can_freeze' => $freezableSummariesCount > 0 && $unapprovedUnpublishedCount === 0 && empty($blockers),
            'can_unfreeze' => $frozenSummariesCount > 0,
            'blockers' => $blockers,
            'warnings' => array_values(array_unique($warnings)),
            'batches' => $batches,
        ];
    }

    /**
     * Review and formally approve calculated unpublished results in a transaction.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function approveResults(array $filters, int $actorId, ?string $notes = null): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $cleanNotes = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null;
        $classGroupId = ! empty($filters['class_group_id']) ? (int) $filters['class_group_id'] : null;

        return DB::transaction(function () use ($filters, $actorId, $cleanNotes, $classGroupId) {
            $unpublishedRows = $this->buildFilteredResultsQuery($filters)
                ->where('is_published', false)
                ->lockForUpdate()
                ->get();

            if ($unpublishedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No unpublished calculated results found matching the selected scope.',
                ]);
            }

            $this->assertResultsNotInFrozenTranscript($unpublishedRows);

            $blockers = $this->collectGovernanceBlockers($unpublishedRows, $classGroupId);
            if ($blockers !== []) {
                throw ValidationException::withMessages([
                    'completeness' => implode(' ', $blockers),
                ]);
            }

            $targets = $unpublishedRows->filter(fn (StudentUnitResult $r) => $r->approval_status !== ResultApprovalStatus::APPROVED->value);
            if ($targets->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'All matching unpublished results are already approved.',
                ]);
            }

            $now = now();
            foreach ($targets as $result) {
                $result->approval_status = ResultApprovalStatus::APPROVED->value;
                $result->approved_by = $actorId;
                $result->approved_at = $now;
                $result->approval_notes = $cleanNotes;
                $result->rejected_by = null;
                $result->rejected_at = null;
                $result->rejection_reason = null;
                $result->save();
            }

            $this->audit()->log(
                'results_approved',
                $targets->first(),
                ['previous_approval_statuses' => $targets->pluck('approval_status')->unique()->values()->all()],
                [
                    'approved_count' => $targets->count(),
                    'result_ids' => $targets->pluck('id')->all(),
                    'semester_ids' => $targets->pluck('semester_id')->unique()->values()->all(),
                    'unit_ids' => $targets->pluck('unit_id')->unique()->values()->all(),
                    'notes' => $cleanNotes,
                ],
                sprintf('Approved %d unpublished result record(s) for publication%s', $targets->count(), $cleanNotes ? " ({$cleanNotes})" : '')
            );

            return [
                'approved_count' => $targets->count(),
                'withheld_count' => $targets->where('result_status', 'withheld')->count(),
                'approved_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Reject calculated unpublished results back for marks or grading review with a mandatory reason.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function rejectResults(array $filters, int $actorId, string $reason): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A rejection reason of at least 5 characters is required.',
            ]);
        }
        $cleanReason = mb_substr($cleanReason, 0, 500);

        return DB::transaction(function () use ($filters, $actorId, $cleanReason) {
            $unpublishedRows = $this->buildFilteredResultsQuery($filters)
                ->where('is_published', false)
                ->lockForUpdate()
                ->get();

            if ($unpublishedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No unpublished results found matching the selected scope to reject.',
                ]);
            }

            $this->assertResultsNotInFrozenTranscript($unpublishedRows);

            $now = now();
            foreach ($unpublishedRows as $result) {
                $result->approval_status = ResultApprovalStatus::REJECTED->value;
                $result->rejected_by = $actorId;
                $result->rejected_at = $now;
                $result->rejection_reason = $cleanReason;
                $result->approved_by = null;
                $result->approved_at = null;
                $result->approval_notes = null;
                $result->save();
            }

            $this->audit()->log(
                'results_rejected',
                $unpublishedRows->first(),
                null,
                [
                    'rejected_count' => $unpublishedRows->count(),
                    'result_ids' => $unpublishedRows->pluck('id')->all(),
                    'reason' => $cleanReason,
                ],
                sprintf('Rejected %d unpublished result record(s): %s', $unpublishedRows->count(), $cleanReason)
            );

            return [
                'rejected_count' => $unpublishedRows->count(),
                'reason' => $cleanReason,
                'rejected_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Automatically invalidate prior unpublished approvals when underlying marks, locks, or assessments change.
     */
    public function invalidateUnpublishedApprovals(int $unitId, int $semesterId, string $reason, ?int $actorId = null): int
    {
        return DB::transaction(function () use ($unitId, $semesterId, $reason, $actorId) {
            $rows = StudentUnitResult::query()
                ->where('unit_id', $unitId)
                ->where('semester_id', $semesterId)
                ->where('is_published', false)
                ->where('approval_status', ResultApprovalStatus::APPROVED->value)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            $note = mb_substr('Approval invalidated automatically: '.trim($reason), 0, 500);
            foreach ($rows as $row) {
                $row->approval_status = ResultApprovalStatus::DRAFT->value;
                $row->approved_by = null;
                $row->approved_at = null;
                $row->approval_notes = $note;
                $row->save();
            }

            $this->audit()->log(
                'results_approval_invalidated',
                $rows->first(),
                ['approval_status' => ResultApprovalStatus::APPROVED->value],
                [
                    'approval_status' => ResultApprovalStatus::DRAFT->value,
                    'invalidated_count' => $rows->count(),
                    'unit_id' => $unitId,
                    'semester_id' => $semesterId,
                    'actor_id' => $actorId,
                    'reason' => $reason,
                ],
                sprintf('Invalidated %d unpublished result approval(s) for Unit #%d / Semester #%d (%s)', $rows->count(), $unitId, $semesterId, $reason)
            );

            return $rows->count();
        });
    }

    /**
     * Automatically invalidate prior unpublished approvals whenever an institutional grading scheme changes.
     */
    public function invalidateApprovalsForScheme(int $gradingSchemeId, string $reason, ?int $actorId = null): int
    {
        return DB::transaction(function () use ($gradingSchemeId, $reason, $actorId) {
            $rows = StudentUnitResult::query()
                ->where('grading_scheme_id', $gradingSchemeId)
                ->where('is_published', false)
                ->where('approval_status', ResultApprovalStatus::APPROVED->value)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                return 0;
            }

            $note = mb_substr('Approval invalidated automatically: '.trim($reason), 0, 500);
            foreach ($rows as $row) {
                $row->approval_status = ResultApprovalStatus::DRAFT->value;
                $row->approved_by = null;
                $row->approved_at = null;
                $row->approval_notes = $note;
                $row->save();
            }

            $this->audit()->log(
                'results_approval_invalidated',
                $rows->first(),
                ['approval_status' => ResultApprovalStatus::APPROVED->value],
                [
                    'approval_status' => ResultApprovalStatus::DRAFT->value,
                    'invalidated_count' => $rows->count(),
                    'grading_scheme_id' => $gradingSchemeId,
                    'actor_id' => $actorId,
                    'reason' => $reason,
                ],
                sprintf('Invalidated %d unpublished result approval(s) linked to GradingScheme #%d (%s)', $rows->count(), $gradingSchemeId, $reason)
            );

            return $rows->count();
        });
    }

    /**
     * Transactionally publish approved, complete results and notify published students safely.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function publishResults(array $filters, int $actorId): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $classGroupId = ! empty($filters['class_group_id']) ? (int) $filters['class_group_id'] : null;

        $txOutcome = DB::transaction(function () use ($filters, $actorId, $classGroupId) {
            $allMatching = $this->buildFilteredResultsQuery($filters)
                ->lockForUpdate()
                ->get();

            if ($allMatching->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No calculated results found matching the selected scope.',
                ]);
            }

            $unpublishedRows = $allMatching->where('is_published', false);
            if ($unpublishedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'All matching results have already been published. Duplicate publication is blocked.',
                ]);
            }

            $this->assertResultsNotInFrozenTranscript($unpublishedRows);

            $blockers = $this->collectGovernanceBlockers($unpublishedRows, $classGroupId);
            if ($blockers !== []) {
                throw ValidationException::withMessages([
                    'completeness' => implode(' ', $blockers),
                ]);
            }

            $unapproved = $unpublishedRows->filter(fn (StudentUnitResult $r) => $r->approval_status !== ResultApprovalStatus::APPROVED->value);
            if ($unapproved->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'approval_status' => sprintf('Cannot publish unapproved results (%d draft or rejected record(s) found). Approve results first.', $unapproved->count()),
                ]);
            }

            $heldBack = $unpublishedRows->filter(fn (StudentUnitResult $r) => $r->result_status === 'withheld');
            $toPublish = $unpublishedRows->filter(fn (StudentUnitResult $r) => $r->result_status !== 'withheld');

            if ($toPublish->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'All matching approved results are marked withheld pending irregularity review and cannot be published.',
                ]);
            }

            $now = now();
            $summaryPairs = [];
            foreach ($toPublish as $row) {
                $row->is_published = true;
                $row->published_by = $actorId;
                $row->published_at = $now;
                $row->withdrawn_by = null;
                $row->withdrawn_at = null;
                $row->withdrawal_reason = null;
                $row->save();

                $summaryPairs[$row->student_profile_id.':'.$row->semester_id] = [
                    'student_id' => (int) $row->student_profile_id,
                    'semester_id' => (int) $row->semester_id,
                ];
            }

            foreach ($summaryPairs as $pair) {
                $this->calculateSemesterSummary($pair['student_id'], $pair['semester_id'], true);
            }

            $this->audit()->log(
                'results_published',
                $toPublish->first(),
                ['is_published' => false],
                [
                    'is_published' => true,
                    'published_count' => $toPublish->count(),
                    'withheld_skipped_count' => $heldBack->count(),
                    'result_ids' => $toPublish->pluck('id')->all(),
                    'semester_ids' => $toPublish->pluck('semester_id')->unique()->values()->all(),
                    'unit_ids' => $toPublish->pluck('unit_id')->unique()->values()->all(),
                ],
                sprintf(
                    'Published %d approved examination result(s)%s.',
                    $toPublish->count(),
                    $heldBack->isNotEmpty() ? sprintf(' (%d withheld record(s) kept unpublished)', $heldBack->count()) : ''
                )
            );

            return [
                'published_count' => $toPublish->count(),
                'withheld_skipped_count' => $heldBack->count(),
                'published_at' => $now->toIso8601String(),
                'published_ids' => $toPublish->pluck('id')->all(),
            ];
        });

        // Notify published students AFTER transaction commits successfully
        $publishedRows = StudentUnitResult::with(['studentProfile.user', 'unit:id,code,name', 'semester:id,name'])
            ->whereIn('id', $txOutcome['published_ids'])
            ->get();

        $notifiedStudents = 0;
        foreach ($publishedRows->groupBy('student_profile_id') as $studentRows) {
            $studentUser = $studentRows->first()?->studentProfile?->user;
            if (! $studentUser) {
                continue;
            }

            $unitCodes = $studentRows->map(fn (StudentUnitResult $r) => $r->unit?->code ?? "Unit #{$r->unit_id}")->unique()->implode(', ');
            $semesterNames = $studentRows->map(fn (StudentUnitResult $r) => $r->semester?->name ?? "Semester #{$r->semester_id}")->unique()->implode(', ');

            app(NotificationDispatchService::class)->notifyUser(
                user: $studentUser,
                title: 'Examination Results Published',
                message: sprintf('Official results for %s (%s) have been published to your academic portal.', $unitCodes, $semesterNames),
                category: 'academic',
                actionUrl: '/academic-records',
                severity: 'success',
                meta: [
                    'unit_ids' => $studentRows->pluck('unit_id')->unique()->values()->all(),
                    'semester_ids' => $studentRows->pluck('semester_id')->unique()->values()->all(),
                ],
                templateCode: 'results_published'
            );
            $notifiedStudents++;
        }

        return [
            'published_count' => $txOutcome['published_count'],
            'withheld_skipped_count' => $txOutcome['withheld_skipped_count'],
            'notified_students' => $notifiedStudents,
            'published_at' => $txOutcome['published_at'],
        ];
    }

    /**
     * Safely withdraw published results for controlled correction under lock-override permission with mandatory justification.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function withdrawPublishedResults(array $filters, int $actorId, string $reason): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A mandatory justification reason of at least 5 characters is required to withdraw published results.',
            ]);
        }
        $cleanReason = mb_substr($cleanReason, 0, 500);

        return DB::transaction(function () use ($filters, $actorId, $cleanReason) {
            $publishedRows = $this->buildFilteredResultsQuery($filters)
                ->where('is_published', true)
                ->lockForUpdate()
                ->get();

            if ($publishedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No published results found matching the selected scope to withdraw.',
                ]);
            }

            $this->assertResultsNotInFrozenTranscript($publishedRows);

            $now = now();
            $summaryPairs = [];
            foreach ($publishedRows as $row) {
                $row->is_published = false;
                $row->approval_status = ResultApprovalStatus::DRAFT->value;
                $row->approved_by = null;
                $row->approved_at = null;
                $row->approval_notes = null;
                $row->withdrawn_by = $actorId;
                $row->withdrawn_at = $now;
                $row->withdrawal_reason = $cleanReason;
                $row->save();

                $summaryPairs[$row->student_profile_id.':'.$row->semester_id] = [
                    'student_id' => (int) $row->student_profile_id,
                    'semester_id' => (int) $row->semester_id,
                ];
            }

            foreach ($summaryPairs as $pair) {
                $this->calculateSemesterSummary($pair['student_id'], $pair['semester_id'], true);
            }

            $this->audit()->log(
                'results_withdrawn',
                $publishedRows->first(),
                ['is_published' => true, 'approval_status' => ResultApprovalStatus::APPROVED->value],
                [
                    'is_published' => false,
                    'approval_status' => ResultApprovalStatus::DRAFT->value,
                    'withdrawn_count' => $publishedRows->count(),
                    'result_ids' => $publishedRows->pluck('id')->all(),
                    'reason' => $cleanReason,
                ],
                sprintf('Withdrew %d published result record(s) to draft for controlled correction: %s', $publishedRows->count(), $cleanReason)
            );

            return [
                'withdrawn_count' => $publishedRows->count(),
                'reason' => $cleanReason,
                'withdrawn_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Guard against any result mutation or withdrawal inside a frozen student-semester transcript.
     *
     * @param  Collection<int, StudentUnitResult>  $results
     */
    protected function assertResultsNotInFrozenTranscript(Collection $results): void
    {
        if ($results->isEmpty()) {
            return;
        }

        $pairs = $results
            ->map(fn (StudentUnitResult $r) => ['student_profile_id' => (int) $r->student_profile_id, 'semester_id' => (int) $r->semester_id])
            ->unique(fn (array $p) => $p['student_profile_id'].':'.$p['semester_id'])
            ->values();

        $frozenCount = StudentSemesterSummary::query()
            ->where('is_frozen_transcript', true)
            ->where(function ($outer) use ($pairs) {
                foreach ($pairs as $pair) {
                    $outer->orWhere(function ($q) use ($pair) {
                        $q->where('student_profile_id', $pair['student_profile_id'])
                            ->where('semester_id', $pair['semester_id']);
                    });
                }
            })
            ->count();

        if ($frozenCount > 0) {
            throw ValidationException::withMessages([
                'frozen_transcript' => sprintf(
                    'Operation blocked: %d affected student semester transcript(s) are officially frozen. Unfreeze the transcript first with an authorized override reason.',
                    $frozenCount
                ),
            ]);
        }
    }

    /**
     * Officially freeze published student semester transcript summaries in the selected scope.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function freezeTranscripts(array $filters, int $actorId, ?string $notes = null): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $cleanNotes = $notes !== null && trim($notes) !== '' ? mb_substr(trim($notes), 0, 500) : null;

        return DB::transaction(function () use ($filters, $actorId, $cleanNotes) {
            $matchingRows = $this->buildFilteredResultsQuery($filters)
                ->lockForUpdate()
                ->get();

            if ($matchingRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No calculated results found matching the selected scope to freeze.',
                ]);
            }

            $publishedRows = $matchingRows->where('is_published', true);
            if ($publishedRows->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'Only published results can be frozen into official transcripts. Publish approved results first.',
                ]);
            }

            $withheldOnlySkipped = $matchingRows
                ->where('is_published', false)
                ->where('result_status', 'withheld')
                ->pluck('student_profile_id')
                ->unique()
                ->diff($publishedRows->pluck('student_profile_id')->unique())
                ->count();

            $unreleasedNonWithheldInFilter = $matchingRows
                ->where('is_published', false)
                ->where('result_status', '!=', 'withheld')
                ->count();

            if ($unreleasedNonWithheldInFilter > 0) {
                throw ValidationException::withMessages([
                    'completeness' => sprintf(
                        'Cannot freeze transcripts while %d unpublished non-withheld unit result(s) remain in the selected scope.',
                        $unreleasedNonWithheldInFilter
                    ),
                ]);
            }

            $targetPairs = $publishedRows
                ->map(fn (StudentUnitResult $r) => ['student_profile_id' => (int) $r->student_profile_id, 'semester_id' => (int) $r->semester_id])
                ->unique(fn (array $p) => $p['student_profile_id'].':'.$p['semester_id'])
                ->values();

            // Verify across the ENTIRE semester for each targeted student that no unpublished non-withheld or incomplete units remain
            foreach ($targetPairs as $pair) {
                $pendingInSemester = StudentUnitResult::query()
                    ->where('student_profile_id', $pair['student_profile_id'])
                    ->where('semester_id', $pair['semester_id'])
                    ->where(function ($q) {
                        $q->where('result_status', 'incomplete')
                            ->orWhere(function ($sq) {
                                $sq->where('is_published', false)
                                    ->where('result_status', '!=', 'withheld');
                            });
                    })
                    ->lockForUpdate()
                    ->count();

                if ($pendingInSemester > 0) {
                    throw ValidationException::withMessages([
                        'completeness' => 'Cannot freeze semester transcript while a targeted student still has unpublished or incomplete unit results in that semester.',
                    ]);
                }
            }

            $now = now();
            $toFreeze = [];
            foreach ($targetPairs as $pair) {
                $summary = StudentSemesterSummary::query()
                    ->where('student_profile_id', $pair['student_profile_id'])
                    ->where('semester_id', $pair['semester_id'])
                    ->lockForUpdate()
                    ->first();

                if (! $summary) {
                    $summary = $this->calculateSemesterSummary($pair['student_profile_id'], $pair['semester_id'], true);
                    $summary = StudentSemesterSummary::whereKey($summary->id)->lockForUpdate()->firstOrFail();
                }

                if (! $summary->is_frozen_transcript) {
                    // Refresh summary snapshot cleanly right before freezing
                    $summary = $this->calculateSemesterSummary($pair['student_profile_id'], $pair['semester_id'], true);
                    $summary = StudentSemesterSummary::whereKey($summary->id)->lockForUpdate()->firstOrFail();
                    $toFreeze[] = $summary;
                }
            }

            if ($toFreeze === []) {
                throw ValidationException::withMessages([
                    'results' => 'All matching published semester transcripts are already frozen.',
                ]);
            }

            foreach ($toFreeze as $summary) {
                $summary->is_frozen_transcript = true;
                $summary->frozen_by = $actorId;
                $summary->frozen_at = $now;
                $summary->freeze_notes = $cleanNotes;
                $summary->unfrozen_by = null;
                $summary->unfrozen_at = null;
                $summary->unfreeze_reason = null;
                $summary->save();
            }

            $frozenCol = collect($toFreeze);
            $this->audit()->log(
                'transcripts_frozen',
                $frozenCol->first(),
                ['is_frozen_transcript' => false],
                [
                    'is_frozen_transcript' => true,
                    'frozen_count' => $frozenCol->count(),
                    'summary_ids' => $frozenCol->pluck('id')->all(),
                    'semester_ids' => $frozenCol->pluck('semester_id')->unique()->values()->all(),
                    'student_ids' => $frozenCol->pluck('student_profile_id')->unique()->values()->all(),
                    'withheld_skipped_count' => $withheldOnlySkipped,
                    'notes' => $cleanNotes,
                ],
                sprintf('Froze %d published student semester transcript(s)%s.', $frozenCol->count(), $cleanNotes ? " ({$cleanNotes})" : '')
            );

            return [
                'frozen_count' => $frozenCol->count(),
                'withheld_skipped_count' => $withheldOnlySkipped,
                'frozen_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Controlled unfreeze of frozen semester transcript summaries under lock-override permission and mandatory reason.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function unfreezeTranscripts(array $filters, int $actorId, string $reason): array
    {
        $this->assertGovernanceScopeProvided($filters);
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A mandatory justification reason of at least 5 characters is required to unfreeze official transcripts.',
            ]);
        }
        $cleanReason = mb_substr($cleanReason, 0, 500);

        return DB::transaction(function () use ($filters, $actorId, $cleanReason) {
            $matchingRows = $this->buildFilteredResultsQuery($filters)
                ->lockForUpdate()
                ->get(['student_profile_id', 'semester_id']);

            $pairs = $matchingRows
                ->map(fn (StudentUnitResult $r) => ['student_profile_id' => (int) $r->student_profile_id, 'semester_id' => (int) $r->semester_id])
                ->unique(fn (array $p) => $p['student_profile_id'].':'.$p['semester_id'])
                ->values();

            $summariesQuery = StudentSemesterSummary::query()
                ->where('is_frozen_transcript', true);

            if ($pairs->isNotEmpty()) {
                $summariesQuery->where(function ($outer) use ($pairs) {
                    foreach ($pairs as $pair) {
                        $outer->orWhere(function ($q) use ($pair) {
                            $q->where('student_profile_id', $pair['student_profile_id'])
                                ->where('semester_id', $pair['semester_id']);
                        });
                    }
                });
            } else {
                if (! empty($filters['semester_id'])) {
                    $summariesQuery->where('semester_id', (int) $filters['semester_id']);
                }
                if (! empty($filters['student_ids']) && is_array($filters['student_ids'])) {
                    $summariesQuery->whereIn('student_profile_id', array_map('intval', $filters['student_ids']));
                }
                if (! empty($filters['program_id'])) {
                    $progId = (int) $filters['program_id'];
                    $summariesQuery->whereHas('studentProfile', fn ($spq) => $spq->where('program_id', $progId));
                }
                if (! empty($filters['class_group_id'])) {
                    $cgId = (int) $filters['class_group_id'];
                    $summariesQuery->whereHas('studentProfile.classes', fn ($cq) => $cq->where('classes.id', $cgId));
                }
            }

            $frozenSummaries = $summariesQuery->lockForUpdate()->get();

            if ($frozenSummaries->isEmpty()) {
                throw ValidationException::withMessages([
                    'results' => 'No frozen semester transcripts found matching the selected scope.',
                ]);
            }

            $now = now();
            foreach ($frozenSummaries as $summary) {
                $summary->is_frozen_transcript = false;
                $summary->unfrozen_by = $actorId;
                $summary->unfrozen_at = $now;
                $summary->unfreeze_reason = $cleanReason;
                $summary->save();
            }

            $this->audit()->log(
                'transcripts_unfrozen',
                $frozenSummaries->first(),
                ['is_frozen_transcript' => true],
                [
                    'is_frozen_transcript' => false,
                    'unfrozen_count' => $frozenSummaries->count(),
                    'summary_ids' => $frozenSummaries->pluck('id')->all(),
                    'semester_ids' => $frozenSummaries->pluck('semester_id')->unique()->values()->all(),
                    'student_ids' => $frozenSummaries->pluck('student_profile_id')->unique()->values()->all(),
                    'reason' => $cleanReason,
                ],
                sprintf('Unfroze %d semester transcript(s) for controlled adjustment: %s', $frozenSummaries->count(), $cleanReason)
            );

            return [
                'unfrozen_count' => $frozenSummaries->count(),
                'reason' => $cleanReason,
                'unfrozen_at' => $now->toIso8601String(),
            ];
        });
    }

    /**
     * Evaluate deterministic institutional academic standing from semester GPA, attempted credits, and failed unit count.
     */
    public function determineAcademicStanding(float $semesterGpa, float $creditsAttempted, int $failedUnitsCount): string
    {
        if ($creditsAttempted <= 0.0) {
            return 'good_standing';
        }

        if ($semesterGpa < 1.50) {
            return 'probation';
        }

        if ($failedUnitsCount > 0 || $semesterGpa < 2.00) {
            return 'supplementary';
        }

        return 'good_standing';
    }

    /**
     * Query draft/calculated/approved/published results for staff governance or strict teacher-scoped read-only inspection.
     *
     * @param  array<string, mixed>  $filters
     */
    public function getResultsList(User $actor, array $filters = []): LengthAwarePaginator
    {
        $isStaffViewer = $actor->isSuperAdmin() || $actor->hasAnyPermission(['results.view_all', 'results.process', 'results.approve', 'results.publish', 'results.freeze']);

        $query = $this->buildFilteredResultsQuery($filters)
            ->with([
                'studentProfile:id,admission_number,first_name,last_name,other_names,program_id,status',
                'studentProfile.program:id,code,name',
                'unit:id,code,name,credit_hours',
                'semester:id,code,name,academic_year_id',
                'semester.academicYear:id,code,name',
                'gradingScheme:id,name,min_exam_pass_percentage',
                'calculator:id,name,username',
                'approver:id,name,username',
                'rejector:id,name,username',
                'publisher:id,name,username',
                'withdrawer:id,name,username',
            ]);

        if (! $isStaffViewer && ($actor->hasRole('teacher') || $actor->teacherProfile)) {
            $teacher = $actor->teacherProfile;
            if (! $teacher) {
                $query->whereRaw('1 = 0');
            } else {
                $assignments = TeacherAssignment::query()
                    ->where('teacher_profile_id', $teacher->id)
                    ->where('status', 'active')
                    ->get(['unit_id', 'semester_id', 'class_group_id']);

                if ($assignments->isEmpty()) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->where(function ($outer) use ($assignments) {
                        foreach ($assignments as $a) {
                            $outer->orWhere(function ($sub) use ($a) {
                                $sub->where('unit_id', $a->unit_id)
                                    ->where('semester_id', $a->semester_id)
                                    ->whereHas('studentProfile.classes', fn ($cq) => $cq->where('classes.id', $a->class_group_id));
                            });
                        }
                    });
                }
            }
        }

        $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));

        $paginator = $query->orderByDesc('calculated_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $items = collect($paginator->items());
        if ($items->isNotEmpty()) {
            $studentIds = $items->pluck('student_profile_id')->unique()->all();
            $semesterIds = $items->pluck('semester_id')->unique()->all();

            $frozenKeys = StudentSemesterSummary::query()
                ->whereIn('student_profile_id', $studentIds)
                ->whereIn('semester_id', $semesterIds)
                ->where('is_frozen_transcript', true)
                ->get(['student_profile_id', 'semester_id'])
                ->mapWithKeys(fn (StudentSemesterSummary $s) => [$s->student_profile_id.':'.$s->semester_id => true])
                ->all();

            foreach ($items as $item) {
                $item->setAttribute('is_frozen_transcript', isset($frozenKeys[$item->student_profile_id.':'.$item->semester_id]));
            }
        }

        return $paginator;
    }

    /**
     * Prevent partially published semesters or cumulative GPAs from leaking unpublished/withheld units to students.
     *
     * @param  Collection<int, StudentUnitResult>  $publishedResults
     * @param  Collection<int, StudentSemesterSummary>  $storedSummaries
     * @param  list<int>|null  $unpublishedSemesterIds
     * @return Collection<int, StudentSemesterSummary>
     */
    public function maskSummariesForPublishedScope(
        int $studentId,
        Collection $publishedResults,
        Collection $storedSummaries,
        ?array $unpublishedSemesterIds = null
    ): Collection {
        if ($storedSummaries->isEmpty()) {
            return $storedSummaries;
        }

        $unpublishedSemesters = $unpublishedSemesterIds ?? StudentUnitResult::query()
            ->where('student_profile_id', $studentId)
            ->where('is_published', false)
            ->distinct()
            ->pluck('semester_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($unpublishedSemesters === []) {
            return $storedSummaries;
        }

        $cumAttempted = 0.0;
        $cumEarned = 0.0;
        $cumQuality = 0.0;

        foreach ($publishedResults as $r) {
            if (! in_array($r->result_status, ['incomplete', 'absent', 'withheld'], true)) {
                $cumAttempted += (float) $r->credit_hours;
                $cumQuality += (float) $r->credit_points;
                if ($r->result_status === 'pass' || (float) $r->grade_point > 0) {
                    $cumEarned += (float) $r->credit_hours;
                }
            }
        }
        $cumGpa = $cumAttempted > 0 ? round($cumQuality / $cumAttempted, 2, PHP_ROUND_HALF_UP) : 0.0;

        return $storedSummaries->map(function (StudentSemesterSummary $summary) use ($publishedResults, $unpublishedSemesters, $cumAttempted, $cumEarned, $cumQuality, $cumGpa) {
            $clone = clone $summary;

            if (in_array((int) $summary->semester_id, $unpublishedSemesters, true)) {
                $semRows = $publishedResults->where('semester_id', $summary->semester_id);
                $semAttempted = 0.0;
                $semEarned = 0.0;
                $semQuality = 0.0;
                $semFailedCount = 0;

                foreach ($semRows as $r) {
                    if (! in_array($r->result_status, ['incomplete', 'absent', 'withheld'], true)) {
                        $semAttempted += (float) $r->credit_hours;
                        $semQuality += (float) $r->credit_points;
                        if ($r->result_status === 'pass' || (float) $r->grade_point > 0) {
                            $semEarned += (float) $r->credit_hours;
                        } else {
                            $semFailedCount++;
                        }
                    }
                }

                $maskedSemGpa = $semAttempted > 0 ? round($semQuality / $semAttempted, 2, PHP_ROUND_HALF_UP) : 0.0;
                $clone->credits_attempted = round($semAttempted, 2);
                $clone->credits_earned = round($semEarned, 2);
                $clone->quality_points = round($semQuality, 2);
                $clone->semester_gpa = $maskedSemGpa;
                $clone->academic_standing = $this->determineAcademicStanding($maskedSemGpa, $semAttempted, $semFailedCount);
            }

            $clone->cumulative_credits_attempted = round($cumAttempted, 2);
            $clone->cumulative_credits_earned = round($cumEarned, 2);
            $clone->cumulative_quality_points = round($cumQuality, 2);
            $clone->cumulative_gpa = $cumGpa;

            return $clone;
        });
    }

    /**
     * Recalculate Semester Summary (GPA & Academic Standing) for a student.
     */
    public function calculateSemesterSummary(int $studentId, int $semesterId, ?bool $overrideLock = null): ?StudentSemesterSummary
    {
        return DB::transaction(function () use ($studentId, $semesterId) {
            $semesterResults = StudentUnitResult::where('student_profile_id', $studentId)
                ->where('semester_id', $semesterId)
                ->get();

            $creditsAttempted = 0.0;
            $creditsEarned = 0.0;
            $qualityPoints = 0.0;
            $failedUnitsCount = 0;

            foreach ($semesterResults as $result) {
                if (! in_array($result->result_status, ['incomplete', 'absent', 'withheld'], true)) {
                    $creditsAttempted += (float) $result->credit_hours;
                    $qualityPoints += (float) $result->credit_points;

                    if ($result->result_status === 'pass' || (float) $result->grade_point > 0) {
                        $creditsEarned += (float) $result->credit_hours;
                    } else {
                        $failedUnitsCount++;
                    }
                }
            }

            $semesterGpa = $creditsAttempted > 0
                ? round($qualityPoints / $creditsAttempted, 2, PHP_ROUND_HALF_UP)
                : 0.0;

            $allResults = StudentUnitResult::where('student_profile_id', $studentId)->get();

            $cumAttempted = 0.0;
            $cumEarned = 0.0;
            $cumQuality = 0.0;

            foreach ($allResults as $result) {
                if (! in_array($result->result_status, ['incomplete', 'absent', 'withheld'], true)) {
                    $cumAttempted += (float) $result->credit_hours;
                    $cumQuality += (float) $result->credit_points;

                    if ($result->result_status === 'pass' || (float) $result->grade_point > 0) {
                        $cumEarned += (float) $result->credit_hours;
                    }
                }
            }

            $cumulativeGpa = $cumAttempted > 0
                ? round($cumQuality / $cumAttempted, 2, PHP_ROUND_HALF_UP)
                : 0.0;
            $academicStanding = $this->determineAcademicStanding($semesterGpa, $creditsAttempted, $failedUnitsCount);

            $summary = StudentSemesterSummary::withTrashed()->where([
                'student_profile_id' => $studentId,
                'semester_id' => $semesterId,
            ])->lockForUpdate()->first();

            if ($summary && $summary->trashed()) {
                $summary->restore();
            }

            if (! $summary) {
                $summary = new StudentSemesterSummary([
                    'student_profile_id' => $studentId,
                    'semester_id' => $semesterId,
                ]);
            }

            if (! $summary->is_frozen_transcript) {
                $summary->credits_attempted = round($creditsAttempted, 2);
                $summary->credits_earned = round($creditsEarned, 2);
                $summary->quality_points = round($qualityPoints, 2);
                $summary->semester_gpa = $semesterGpa;
                $summary->cumulative_credits_attempted = round($cumAttempted, 2);
                $summary->cumulative_credits_earned = round($cumEarned, 2);
                $summary->cumulative_quality_points = round($cumQuality, 2);
                $summary->cumulative_gpa = $cumulativeGpa;
                $summary->academic_standing = $academicStanding;
                $summary->save();
            }

            return $summary;
        });
    }

    /**
     * Resolve eligible calculation candidates for a unit+semester (+ optional cohort/program).
     *
     * @return Collection<int, StudentProfile>
     */
    protected function getEligibleCalculationStudents(
        int $unitId,
        int $semesterId,
        ?int $classGroupId = null,
        ?int $programId = null
    ): Collection {
        $semester = Semester::find($semesterId);
        $ayId = $semester?->academic_year_id;

        return StudentProfile::query()
            ->where(function ($outer) use ($unitId, $semesterId, $ayId, $classGroupId) {
                // Path 1: Active student with approved unit registration (+ cohort match)
                $outer->where(function ($regQ) use ($unitId, $semesterId, $ayId, $classGroupId) {
                    $regQ->where('status', StudentStatus::ACTIVE->value)
                        ->when($classGroupId, function ($q, $cid) {
                            $q->whereHas('classes', fn ($cq) => $cq->where('classes.id', $cid)->where('class_student.status', 'active'));
                        })
                        ->whereHas('unitRegistrations', function ($urq) use ($unitId, $semesterId, $ayId) {
                            $urq->where('semester_id', $semesterId)
                                ->when($ayId, fn ($q) => $q->where('academic_year_id', $ayId))
                                ->where('status', 'approved')
                                ->whereHas('items', fn ($iq) => $iq->where('unit_id', $unitId)->where('status', 'enrolled'));
                        });
                })
                // Path 2: Students who already recorded an ExamMark on a locked regular exam paper in this scope
                    ->orWhereHas('examMarks', function ($emq) use ($unitId, $semesterId, $classGroupId) {
                        $emq->whereHas('examPaper', function ($epq) use ($unitId, $semesterId, $classGroupId) {
                            $epq->where('unit_id', $unitId)
                                ->where('status', ExamPaperStatus::LOCKED->value)
                                ->whereNotIn('exam_type', ['supplementary', 'special'])
                                ->whereHas('examPeriod', fn ($pq) => $pq->where('semester_id', $semesterId))
                                ->when($classGroupId, fn ($cq, $cid) => $cq->where('class_group_id', $cid));
                        });
                    });
            })
            ->when($programId, fn ($q, $pid) => $q->where('program_id', $pid))
            ->orderBy('admission_number')
            ->orderBy('id')
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * Resolve locked/unlocked coursework and regular exam components scoped cleanly to a student.
     *
     * @return array<string, mixed>
     */
    protected function resolveStudentComponents(int $studentId, int $unitId, int $semesterId): array
    {
        $activeClassIds = DB::table('class_student')
            ->where('student_profile_id', $studentId)
            ->where('status', 'active')
            ->pluck('class_group_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $semester = Semester::find($semesterId);
        $allCohortIds = DB::table('class_student')
            ->join('classes', 'classes.id', '=', 'class_student.class_group_id')
            ->where('class_student.student_profile_id', $studentId)
            ->when($semester?->academic_year_id, fn ($q, $ayId) => $q->where('classes.academic_year_id', $ayId))
            ->pluck('class_student.class_group_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $scoredAssessmentIds = AssessmentScore::where('student_profile_id', $studentId)
            ->pluck('assessment_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $assessmentsQuery = Assessment::query()
            ->whereHas('teacherAssignment', function ($q) use ($unitId, $semesterId) {
                $q->where('unit_id', $unitId)
                    ->where('semester_id', $semesterId);
            });

        if (! empty($activeClassIds)) {
            $assessmentsQuery->where(function ($q) use ($activeClassIds, $scoredAssessmentIds) {
                $q->whereHas('teacherAssignment', fn ($tq) => $tq->whereIn('class_group_id', $activeClassIds));
                if (! empty($scoredAssessmentIds)) {
                    $q->orWhereIn('id', $scoredAssessmentIds);
                }
            });
        } elseif (! empty($allCohortIds) || ! empty($scoredAssessmentIds)) {
            $assessmentsQuery->where(function ($q) use ($scoredAssessmentIds, $allCohortIds) {
                if (! empty($scoredAssessmentIds)) {
                    $q->whereIn('id', $scoredAssessmentIds);
                }
                if (! empty($allCohortIds)) {
                    $q->orWhereHas('teacherAssignment', fn ($tq) => $tq->whereIn('class_group_id', $allCohortIds));
                }
            });
        }

        $assessments = $assessmentsQuery->get();
        $scoresByAssessment = $assessments->isEmpty()
            ? collect()
            : AssessmentScore::whereIn('assessment_id', $assessments->pluck('id'))
                ->where('student_profile_id', $studentId)
                ->get()
                ->keyBy('assessment_id');

        $markedPaperIds = ExamMark::where('student_profile_id', $studentId)
            ->pluck('exam_paper_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $examPapers = ExamPaper::query()
            ->where('unit_id', $unitId)
            ->whereHas('examPeriod', fn ($q) => $q->where('semester_id', $semesterId))
            ->whereNotIn('exam_type', ['supplementary', 'special', 'retake'])
            ->where('status', '!=', ExamPaperStatus::CANCELLED->value)
            ->where(function ($q) use ($activeClassIds, $allCohortIds, $markedPaperIds) {
                $q->whereNull('class_group_id');
                $targetCohorts = array_values(array_unique(array_merge($activeClassIds, $allCohortIds)));
                if (! empty($targetCohorts)) {
                    $q->orWhereIn('class_group_id', $targetCohorts);
                }
                if (! empty($markedPaperIds)) {
                    $q->orWhereIn('id', $markedPaperIds);
                }
            })
            ->get();

        $marksByPaper = $examPapers->isEmpty()
            ? collect()
            : ExamMark::whereIn('exam_paper_id', $examPapers->pluck('id'))
                ->where('student_profile_id', $studentId)
                ->get()
                ->keyBy('exam_paper_id');

        return [
            'assessments' => $assessments,
            'assessment_scores' => $scoresByAssessment,
            'exam_papers' => $examPapers,
            'exam_marks' => $marksByPaper,
        ];
    }

    protected function assessmentStatus(Assessment $assessment): string
    {
        $status = $assessment->status;

        return $status instanceof \BackedEnum ? (string) $status->value : strtolower(trim((string) $status));
    }

    /**
     * Summarize component weights across targeted candidates or unit cohort.
     *
     * @param  Collection<int, Assessment>  $assessmentsAll
     * @param  Collection<int, ExamPaper>  $papersAll
     * @param  Collection<int, StudentProfile>  $candidates
     * @return array<string, mixed>
     */
    protected function summarizeComponentWeights(
        Collection $assessmentsAll,
        Collection $papersAll,
        Collection $candidates,
        ?int $classGroupId
    ): array {
        if ($classGroupId !== null || $candidates->isEmpty()) {
            $lockedAssessments = $assessmentsAll->filter(fn (Assessment $a) => $this->assessmentStatus($a) === 'locked');
            $lockedPapers = $papersAll->filter(fn (ExamPaper $p) => $p->statusEnum() === ExamPaperStatus::LOCKED);

            $cw = round((float) $lockedAssessments->sum('weight'), 2);
            $ew = round((float) $lockedPapers->sum('weight'), 2);
            $tot = round($cw + $ew, 2);

            return [
                'coursework_weight' => $cw,
                'exam_weight' => $ew,
                'total_weight' => $tot,
                'weights_valid' => $tot > 0 && abs($tot - 100.0) <= 0.01,
                'assessment_count' => $lockedAssessments->count(),
                'exam_paper_count' => $lockedPapers->count(),
            ];
        }

        // Group weights accurately using first eligible candidate cohort or classless sum
        $sample = $candidates->first();
        $firstUnitPaper = $papersAll->first();
        if ($sample && $firstUnitPaper) {
            $components = $this->resolveStudentComponents(
                $sample->id,
                (int) $firstUnitPaper->unit_id,
                (int) ($firstUnitPaper->examPeriod?->semester_id ?? 0)
            );
            $cw = round((float) $components['assessments']->filter(fn (Assessment $a) => $this->assessmentStatus($a) === 'locked')->sum('weight'), 2);
            $ew = round((float) $components['exam_papers']->filter(fn (ExamPaper $p) => $p->statusEnum() === ExamPaperStatus::LOCKED)->sum('weight'), 2);
            $tot = round($cw + $ew, 2);

            return [
                'coursework_weight' => $cw,
                'exam_weight' => $ew,
                'total_weight' => $tot,
                'weights_valid' => $tot > 0 && abs($tot - 100.0) <= 0.01,
                'assessment_count' => $components['assessments']->count(),
                'exam_paper_count' => $components['exam_papers']->count(),
            ];
        }

        $lockedAssessments = $assessmentsAll->filter(fn (Assessment $a) => $this->assessmentStatus($a) === 'locked');
        $lockedPapers = $papersAll->filter(fn (ExamPaper $p) => $p->statusEnum() === ExamPaperStatus::LOCKED);
        $cw = round((float) $lockedAssessments->sum('weight'), 2);
        $ew = round((float) $lockedPapers->sum('weight'), 2);
        $tot = round($cw + $ew, 2);

        return [
            'coursework_weight' => $cw,
            'exam_weight' => $ew,
            'total_weight' => $tot,
            'weights_valid' => $tot > 0 && abs($tot - 100.0) <= 0.01,
            'assessment_count' => $lockedAssessments->count(),
            'exam_paper_count' => $lockedPapers->count(),
        ];
    }

    /**
     * Guard against silently mutating primary marks, coursework, or exam structure
     * after results for that unit & semester have been published or transcripts frozen.
     *
     * @param  array<int>|null  $studentIds
     */
    public function assertUnitSemesterNotPublishedOrFrozen(
        int $unitId,
        int $semesterId,
        ?array $studentIds = null,
        string $actionContext = 'modify source academic records'
    ): void {
        if ($unitId <= 0 || $semesterId <= 0) {
            return;
        }

        $publishedExists = StudentUnitResult::query()
            ->where('unit_id', $unitId)
            ->where('semester_id', $semesterId)
            ->where('is_published', true)
            ->when(
                is_array($studentIds) && $studentIds !== [],
                fn ($q) => $q->whereIn('student_profile_id', $studentIds)
            )
            ->exists();

        if ($publishedExists) {
            throw ValidationException::withMessages([
                'results' => "Cannot {$actionContext} because results for this unit and semester are already published. Withdraw publication or use the supplementary/special revision workflow first.",
            ]);
        }

        $frozenStudentQuery = StudentSemesterSummary::query()
            ->where('semester_id', $semesterId)
            ->where('is_frozen', true);

        if (is_array($studentIds) && $studentIds !== []) {
            $frozenStudentQuery->whereIn('student_profile_id', $studentIds);
        } else {
            $frozenStudentQuery->whereIn(
                'student_profile_id',
                StudentUnitResult::query()
                    ->select('student_profile_id')
                    ->where('unit_id', $unitId)
                    ->where('semester_id', $semesterId)
            );
        }

        if ($frozenStudentQuery->exists()) {
            throw ValidationException::withMessages([
                'results' => "Cannot {$actionContext} because one or more affected student semester transcripts are frozen. Unfreeze the transcript with authorization first.",
            ]);
        }
    }
}
