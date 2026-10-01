<?php

namespace App\Services;

use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\StudentProfile;
use App\Enums\AssessmentStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssessmentService
{
    public function isEditable(Assessment $assessment): bool
    {
        if ($assessment->status === AssessmentStatus::LOCKED) {
            return false;
        }

        $editWindowDays = config('assessments.edit_window_days', 7);
        
        if ($assessment->created_at && $assessment->created_at->diffInDays(now()) > $editWindowDays) {
            return false;
        }

        return true;
    }

    public function getEligibleStudents(Assessment $assessment)
    {
        $assignment = $assessment->teacherAssignment;

        return StudentProfile::where('is_active', true)
            ->whereHas('classes', function ($query) use ($assignment) {
                $query->where('class_groups.id', $assignment->class_group_id)
                      ->where('class_student.is_active', true);
            })
            ->whereHas('unitRegistrations', function ($query) use ($assignment) {
                $query->where('unit_id', $assignment->unit_id)
                      ->where('semester_id', $assignment->semester_id)
                      ->where('status', 'approved');
            })
            ->get();
    }

    public function submitScores(Assessment $assessment, array $scores, bool $overrideLock = false): void
    {
        if (!$this->isEditable($assessment) && !$overrideLock) {
            throw ValidationException::withMessages([
                'assessment' => 'This assessment is locked or past the editing window.',
            ]);
        }

        $eligibleStudentIds = $this->getEligibleStudents($assessment)->pluck('id')->toArray();

        DB::transaction(function () use ($assessment, $scores, $eligibleStudentIds) {
            foreach ($scores as $scoreData) {
                $studentId = $scoreData['student_profile_id'];
                $scoreValue = $scoreData['score'];

                if (!in_array($studentId, $eligibleStudentIds)) {
                    throw ValidationException::withMessages([
                        "scores.{$studentId}" => "Student ID {$studentId} is not eligible for this assessment.",
                    ]);
                }

                if ($scoreValue < 0 || $scoreValue > $assessment->max_score) {
                    throw ValidationException::withMessages([
                        "scores.{$studentId}" => "Score must be between 0 and {$assessment->max_score}.",
                    ]);
                }

                AssessmentScore::updateOrCreate(
                    [
                        'assessment_id' => $assessment->id,
                        'student_profile_id' => $studentId,
                    ],
                    [
                        'score' => $scoreValue,
                        'remarks' => $scoreData['remarks'] ?? null,
                    ]
                );
            }
        });
    }
}
