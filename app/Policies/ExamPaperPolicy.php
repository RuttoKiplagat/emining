<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\TeacherAssignmentStatus;
use App\Models\ExamPaper;
use App\Models\SupplementarySpecialExam;
use App\Models\TeacherAssignment;
use App\Models\User;

class ExamPaperPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['exams.view', 'exams.view_all', 'examinations.view_all', 'exams.manage_papers', 'exams.manage_periods'])
            || ($user->hasRole('teacher') && $user->hasAnyPermission(['examinations.enter_marks', 'exams.enter_marks']));
    }

    public function view(User $user, ExamPaper $examPaper): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($user->hasAnyPermission(['exams.manage_papers', 'exams.manage_periods', 'exams.view_all', 'examinations.view_all'])) {
            return true;
        }

        if ($user->hasRole('teacher') || $user->teacherProfile) {
            return $this->teacherAssignedToExamPaper($user, $examPaper, true);
        }

        return true;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('exams.manage_papers');
    }

    public function update(User $user, ExamPaper $examPaper): bool
    {
        return $user->hasPermission('exams.manage_papers');
    }

    public function transition(User $user, ExamPaper $examPaper): bool
    {
        return $user->hasAnyPermission(['exams.manage_papers', 'examinations.approve_results', 'examinations.manage']);
    }

    public function viewCandidates(User $user, ExamPaper $examPaper): bool
    {
        if ($user->isSuperAdmin() || $user->hasAnyPermission(['exams.manage_papers', 'exams.manage_periods', 'exams.view_all', 'examinations.view_all', 'examinations.approve_results'])) {
            return true;
        }

        if ($user->hasRole('teacher') || $user->teacherProfile) {
            return $user->hasAnyPermission(['examinations.enter_marks', 'exams.enter_marks', 'assessments.manage', 'exams.view'])
                && $this->teacherAssignedToExamPaper($user, $examPaper, false);
        }

        return false;
    }

    public function score(User $user, ExamPaper $examPaper): bool
    {
        if ($user->isSuperAdmin() || $user->hasAnyPermission(['exams.manage_papers', 'exams.manage_periods', 'examination.override_lock'])) {
            return $user->hasAnyPermission(['exams.enter_marks', 'examinations.enter_marks', 'exams.manage_papers', 'examination.override_lock']);
        }

        if ($user->hasRole('teacher') || $user->teacherProfile) {
            if (! $user->hasAnyPermission(['exams.enter_marks', 'examinations.enter_marks'])) {
                return false;
            }

            return $this->teacherAssignedToExamPaper($user, $examPaper, false);
        }

        return $user->hasAnyPermission(['exams.enter_marks', 'examinations.enter_marks']);
    }

    public function lockMarks(User $user, ExamPaper $examPaper): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission([
            'exams.manage_papers',
            'examinations.approve_results',
            'examinations.manage',
        ]);
    }

    public function overrideMarks(User $user, ExamPaper $examPaper): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('examination.override_lock');
    }

    public function teacherAssignedToExamPaper(User $user, ExamPaper $examPaper, bool $includeInvigilator = false): bool
    {
        $teacher = $user->teacherProfile;
        if (! $teacher) {
            return false;
        }

        if ($includeInvigilator && (int) $examPaper->invigilator_id === (int) $teacher->id) {
            return true;
        }

        $examPaper->loadMissing('examPeriod');
        $semesterId = $examPaper->examPeriod?->semester_id;

        $directAssigned = TeacherAssignment::where('teacher_profile_id', $teacher->id)
            ->where('unit_id', $examPaper->unit_id)
            ->when($semesterId, fn ($q) => $q->where('semester_id', $semesterId))
            ->when($examPaper->class_group_id, fn ($q, $classId) => $q->where('class_group_id', $classId))
            ->where('status', TeacherAssignmentStatus::ACTIVE->value)
            ->exists();

        if ($directAssigned) {
            return true;
        }

        if ($examPaper->typeEnum()->isRemedial()) {
            $remedialSemIds = SupplementarySpecialExam::query()
                ->where('approval_status', 'approved')
                ->where('unit_id', $examPaper->unit_id)
                ->where('exam_type', $examPaper->typeEnum()->value)
                ->where(function ($q) use ($examPaper) {
                    $q->where('exam_paper_id', $examPaper->id)
                        ->orWhere(function ($sq) use ($examPaper) {
                            $sq->whereNull('exam_paper_id')
                                ->where('exam_period_id', $examPaper->exam_period_id);
                        });
                })
                ->whereNotNull('semester_id')
                ->pluck('semester_id')
                ->unique()
                ->all();

            if ($remedialSemIds !== []) {
                return TeacherAssignment::where('teacher_profile_id', $teacher->id)
                    ->where('unit_id', $examPaper->unit_id)
                    ->whereIn('semester_id', $remedialSemIds)
                    ->when($examPaper->class_group_id, fn ($q, $classId) => $q->where('class_group_id', $classId))
                    ->where('status', TeacherAssignmentStatus::ACTIVE->value)
                    ->exists();
            }
        }

        return false;
    }
}
