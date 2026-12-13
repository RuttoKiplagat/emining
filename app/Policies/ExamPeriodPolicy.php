<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ExamPeriod;
use App\Models\User;

class ExamPeriodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['exams.view', 'exams.view_all', 'examinations.view_all', 'exams.manage_periods', 'exams.manage_papers'])
            || ($user->hasRole('teacher') && $user->hasPermission('examinations.enter_marks'));
    }

    public function view(User $user, ExamPeriod $examPeriod): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('exams.manage_periods');
    }

    public function update(User $user, ExamPeriod $examPeriod): bool
    {
        return $user->hasPermission('exams.manage_periods');
    }

    public function transition(User $user, ExamPeriod $examPeriod): bool
    {
        return $user->hasAnyPermission(['exams.manage_periods', 'examinations.manage']);
    }
}
