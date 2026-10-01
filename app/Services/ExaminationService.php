<?php

namespace App\Services;

use App\Models\ExamPaper;
use App\Models\ExamMark;
use App\Models\StudentProfile;
use App\Enums\ExamPaperStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ExaminationService
{
    public function getEligibleStudents(ExamPaper $examPaper)
    {
        $period = $examPaper->examPeriod;
        $unitId = $examPaper->unit_id;

        return StudentProfile::where('is_active', true)
            ->whereHas('unitRegistrations', function ($query) use ($unitId, $period) {
                $query->where('unit_id', $unitId)
                      ->where('semester_id', $period->semester_id)
                      ->where('status', 'approved');
            })
            ->get();
    }

    public function submitMarks(ExamPaper $examPaper, array $marks, bool $overrideLock = false): void
    {
        $editableStatuses = [ExamPaperStatus::SCHEDULED, ExamPaperStatus::MARKS_ENTRY];

        if (!in_array($examPaper->status, $editableStatuses) && !$overrideLock) {
            throw ValidationException::withMessages([
                'exam_paper' => 'This exam paper is not open for marks entry.',
            ]);
        }

        $eligibleStudentIds = $this->getEligibleStudents($examPaper)->pluck('id')->toArray();

        DB::transaction(function () use ($examPaper, $marks, $eligibleStudentIds) {
            foreach ($marks as $markData) {
                $studentId = $markData['student_profile_id'];
                $scoreValue = $markData['score'] ?? null;
                $isAbsent = $markData['is_absent'] ?? false;
                $irregularity = $markData['irregularity_reported'] ?? false;

                if (!in_array($studentId, $eligibleStudentIds)) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => "Student ID {$studentId} is not eligible for this exam.",
                    ]);
                }

                if (!$isAbsent && $scoreValue === null) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => "A score must be provided if the student is not absent.",
                    ]);
                }

                if ($scoreValue !== null && ($scoreValue < 0 || $scoreValue > $examPaper->max_score)) {
                    throw ValidationException::withMessages([
                        "marks.{$studentId}" => "Score must be between 0 and {$examPaper->max_score}.",
                    ]);
                }

                ExamMark::updateOrCreate(
                    [
                        'exam_paper_id' => $examPaper->id,
                        'student_profile_id' => $studentId,
                    ],
                    [
                        'score' => $isAbsent ? null : $scoreValue,
                        'is_absent' => $isAbsent,
                        'irregularity_reported' => $irregularity,
                        'remarks' => $markData['remarks'] ?? null,
                    ]
                );
            }
        });
    }
}
