<?php

namespace App\Services;

use App\Enums\AssessmentStatus;
use App\Enums\EnrollmentStatus;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\StudentProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AssessmentService
{
    public function isEditable(Assessment $assessment): bool
    {
        $assessment->loadMissing('teacherAssignment');
        if (! $assessment->teacherAssignment || ! $assessment->teacherAssignment->isActive()) {
            return false;
        }

        $status = $assessment->status instanceof AssessmentStatus
            ? $assessment->status->value
            : (string) $assessment->status;

        if ($status === AssessmentStatus::LOCKED->value) {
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
        if (! $assignment) {
            return collect();
        }

        return StudentProfile::where('status', 'active')
            ->whereHas('classes', function ($query) use ($assignment) {
                $query->where('classes.id', $assignment->class_group_id)
                    ->where('class_student.status', 'active');
            })
            ->where(function ($query) use ($assignment) {
                $query->whereDoesntHave('enrollments', fn ($eq) => $eq->where('academic_year_id', $assignment->academic_year_id))
                    ->orWhereHas('enrollments', fn ($eq) => $eq->where('academic_year_id', $assignment->academic_year_id)->where('status', EnrollmentStatus::ACTIVE->value));
            })
            ->whereHas('unitRegistrations', function ($query) use ($assignment) {
                $query->where('academic_year_id', $assignment->academic_year_id)
                    ->where('semester_id', $assignment->semester_id)
                    ->where('status', 'approved')
                    ->whereHas('items', function ($iq) use ($assignment) {
                        $iq->where('unit_id', $assignment->unit_id)
                            ->where('status', 'enrolled');
                    });
            })
            ->get();
    }

    public function submitScores(Assessment $assessment, array $scores, bool $overrideLock = false): void
    {
        DB::transaction(function () use ($assessment, $scores, $overrideLock) {
            $locked = Assessment::with('teacherAssignment')
                ->where('id', $assessment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->teacherAssignment || ! $locked->teacherAssignment->isActive()) {
                throw ValidationException::withMessages([
                    'assessment' => 'Cannot submit scores because the linked teaching assignment is not active.',
                ]);
            }

            if (! $this->isEditable($locked) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'assessment' => 'This assessment is locked or past the editing window.',
                ]);
            }

            if ($locked->teacherAssignment) {
                $payloadStudentIds = array_values(array_filter(array_map(
                    fn ($s) => isset($s['student_profile_id']) ? (int) $s['student_profile_id'] : 0,
                    $scores
                )));
                app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                    (int) $locked->teacherAssignment->unit_id,
                    (int) $locked->teacherAssignment->semester_id,
                    $payloadStudentIds !== [] ? $payloadStudentIds : null,
                    'modify coursework scores'
                );
            }

            $eligibleStudentIds = $this->getEligibleStudents($locked)->pluck('id')->toArray();

            foreach ($scores as $scoreData) {
                $studentId = $scoreData['student_profile_id'];
                $scoreValue = $scoreData['score'];

                if (! in_array($studentId, $eligibleStudentIds)) {
                    throw ValidationException::withMessages([
                        "scores.{$studentId}" => "Student ID {$studentId} is not eligible for this assessment.",
                    ]);
                }

                if ($scoreValue < 0 || $scoreValue > $locked->max_score) {
                    throw ValidationException::withMessages([
                        "scores.{$studentId}" => "Score must be between 0 and {$locked->max_score}.",
                    ]);
                }

                $existingScore = AssessmentScore::withTrashed()
                    ->where('assessment_id', $locked->id)
                    ->where('student_profile_id', $studentId)
                    ->lockForUpdate()
                    ->first();

                if ($existingScore) {
                    if ($existingScore->trashed()) {
                        $existingScore->restore();
                    }
                    $existingScore->update([
                        'score' => $scoreValue,
                        'remarks' => $scoreData['remarks'] ?? null,
                    ]);
                } else {
                    AssessmentScore::create([
                        'assessment_id' => $locked->id,
                        'student_profile_id' => $studentId,
                        'score' => $scoreValue,
                        'remarks' => $scoreData['remarks'] ?? null,
                    ]);
                }
            }

            if ($locked->teacherAssignment) {
                app(ResultConsolidationService::class)->invalidateUnpublishedApprovals(
                    (int) $locked->teacherAssignment->unit_id,
                    (int) $locked->teacherAssignment->semester_id,
                    "Coursework scores modified for assessment '{$locked->title}'",
                    auth()->id() ? (int) auth()->id() : null
                );
            }
        });
    }
}
