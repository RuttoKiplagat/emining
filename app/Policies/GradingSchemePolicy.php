<?php

namespace App\Policies;

use App\Models\User;
use App\Models\GradingScheme;

class GradingSchemePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('grading_schemes.view');
    }

    public function view(User $user, GradingScheme $gradingScheme): bool
    {
        return $user->hasPermission('grading_schemes.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('grading_schemes.manage');
    }

    public function update(User $user, GradingScheme $gradingScheme): bool
    {
        return $user->hasPermission('grading_schemes.manage');
    }
}
