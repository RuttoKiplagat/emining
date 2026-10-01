<?php

namespace App\Services;

use App\Models\StudentProfile;
use App\Models\Unit;
use App\Models\Semester;
use App\Models\StudentUnitResult;
use App\Models\StudentSemesterSummary;
use App\Models\GradingScheme;
use App\Models\GradingSchemeRule;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\ExamPaper;
use App\Models\ExamMark;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ResultConsolidationService
{
    /**
     * Consolidate results for a specific student, unit, and semester.
     * Uses the given grading scheme.
     */
    public function processUnitResult(int $studentId, int $unitId, int $semesterId, GradingScheme $scheme): ?StudentUnitResult
    {
        return DB::transaction(function () use ($studentId, $unitId, $semesterId, $scheme) {
            $unit = Unit::findOrFail($unitId);

            // 1. Calculate Coursework
            $assessments = Assessment::where('status', 'locked')
                ->whereHas('teacherAssignment', function ($q) use ($unitId, $semesterId) {
                    $q->where('unit_id', $unitId)
                      ->where('semester_id', $semesterId);
                })
                ->get();

            $courseworkScore = 0;
            $missingCoursework = false;

            foreach ($assessments as $assessment) {
                $scoreRecord = AssessmentScore::where('assessment_id', $assessment->id)
                    ->where('student_profile_id', $studentId)
                    ->first();

                if (!$scoreRecord) {
                    $missingCoursework = true;
                    continue;
                }

                if ($assessment->max_score > 0) {
                    $percentage = ($scoreRecord->score / $assessment->max_score) * 100;
                    $contribution = ($percentage * $assessment->weight) / 100;
                    $courseworkScore += $contribution;
                }
            }

            // 2. Calculate Exam
            $examPapers = ExamPaper::whereIn('status', ['approved', 'locked'])
                ->whereHas('examPeriod', function($q) use ($semesterId) {
                    $q->where('semester_id', $semesterId);
                })
                ->where('unit_id', $unitId)
                ->get();

            $examScore = 0;
            $missingExam = false;
            $isAbsent = false;

            foreach ($examPapers as $paper) {
                $markRecord = ExamMark::where('exam_paper_id', $paper->id)
                    ->where('student_profile_id', $studentId)
                    ->first();

                if (!$markRecord) {
                    $missingExam = true;
                    continue;
                }

                if ($markRecord->is_absent) {
                    $isAbsent = true;
                } else if ($markRecord->score !== null && $paper->max_score > 0) {
                    $percentage = ($markRecord->score / $paper->max_score) * 100;
                    $contribution = ($percentage * $paper->weight) / 100;
                    $examScore += $contribution;
                }
            }

            // 3. Determine Result Status
            $totalScore = $courseworkScore + $examScore;
            $resultStatus = 'processed';

            if ($isAbsent) {
                $resultStatus = 'absent';
            } elseif ($missingCoursework || $missingExam) {
                $resultStatus = 'incomplete';
            }

            // 4. Map to Grading Scheme Rule
            $rule = GradingSchemeRule::where('grading_scheme_id', $scheme->id)
                ->where('min_score', '<=', $totalScore)
                ->where('max_score', '>=', $totalScore)
                ->first();

            $grade = null;
            $gradePoint = 0;
            $isPassing = false;

            if ($rule && $resultStatus === 'processed') {
                $grade = $rule->grade;
                $gradePoint = $rule->grade_point;
                $isPassing = $rule->is_passing;
                $resultStatus = $isPassing ? 'pass' : 'fail';
            } elseif ($resultStatus === 'incomplete' || $resultStatus === 'absent') {
                $grade = 'INC';
                $gradePoint = 0;
            }

            $creditHours = $unit->credit_hours;
            $creditPoints = $gradePoint * $creditHours;

            // 5. Save Idempotently
            $unitResult = StudentUnitResult::firstOrNew([
                'student_profile_id' => $studentId,
                'unit_id' => $unitId,
                'semester_id' => $semesterId,
            ]);

            if (in_array($unitResult->result_status, ['published', 'frozen']) && !request()->user()?->can('results.override_lock')) {
                // Ignore update if locked and no override
            } else {
                $unitResult->coursework_score = $courseworkScore;
                $unitResult->exam_score = $examScore;
                $unitResult->total_score = $totalScore;
                $unitResult->grade = $grade;
                $unitResult->grade_point = $gradePoint;
                $unitResult->credit_hours = $creditHours;
                $unitResult->credit_points = $creditPoints;
                $unitResult->result_status = $resultStatus;
                $unitResult->save();
            }

            return $unitResult;
        });
    }

    /**
     * Recalculate Semester Summary (GPA) for a student
     */
    public function calculateSemesterSummary(int $studentId, int $semesterId): ?StudentSemesterSummary
    {
        return DB::transaction(function () use ($studentId, $semesterId) {
            $semesterResults = StudentUnitResult::where('student_profile_id', $studentId)
                ->where('semester_id', $semesterId)
                ->get();

            $creditsAttempted = 0;
            $creditsEarned = 0;
            $qualityPoints = 0;

            foreach ($semesterResults as $result) {
                if (!in_array($result->result_status, ['incomplete', 'absent'])) {
                    $creditsAttempted += $result->credit_hours;
                    $qualityPoints += $result->credit_points;
                    
                    if ($result->result_status === 'pass' || $result->grade_point > 0) {
                        $creditsEarned += $result->credit_hours;
                    }
                }
            }

            $semesterGpa = $creditsAttempted > 0 ? ($qualityPoints / $creditsAttempted) : 0;

            $allResults = StudentUnitResult::where('student_profile_id', $studentId)->get();
            
            $cumAttempted = 0;
            $cumEarned = 0;
            $cumQuality = 0;

            foreach ($allResults as $result) {
                if (!in_array($result->result_status, ['incomplete', 'absent'])) {
                    $cumAttempted += $result->credit_hours;
                    $cumQuality += $result->credit_points;
                    
                    if ($result->result_status === 'pass' || $result->grade_point > 0) {
                        $cumEarned += $result->credit_hours;
                    }
                }
            }

            $cumulativeGpa = $cumAttempted > 0 ? ($cumQuality / $cumAttempted) : 0;
            $academicStanding = 'good_standing';

            $summary = StudentSemesterSummary::firstOrNew([
                'student_profile_id' => $studentId,
                'semester_id' => $semesterId,
            ]);

            if ($summary->is_frozen_transcript && !request()->user()?->can('results.override_lock')) {
                // Return untouched
            } else {
                $summary->credits_attempted = $creditsAttempted;
                $summary->credits_earned = $creditsEarned;
                $summary->quality_points = $qualityPoints;
                $summary->semester_gpa = $semesterGpa;
                $summary->cumulative_credits_attempted = $cumAttempted;
                $summary->cumulative_credits_earned = $cumEarned;
                $summary->cumulative_quality_points = $cumQuality;
                $summary->cumulative_gpa = $cumulativeGpa;
                $summary->academic_standing = $academicStanding;
                $summary->save();
            }

            return $summary;
        });
    }
}
