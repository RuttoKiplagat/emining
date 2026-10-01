<?php

namespace App\Policies;

use App\Models\ExamPeriod;
use App\Models\User;

class ExamPeriodPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('exams.view');
    }

    public function view(User $user, ExamPeriod $examPeriod): bool
    {
        return $user->hasPermission('exams.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('exams.manage_periods');
    }

    public function update(User $user, ExamPeriod $examPeriod): bool
    {
        return $user->hasPermission('exams.manage_periods');
    }
}
