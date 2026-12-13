<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AssessmentType;
use App\Models\User;

class AssessmentTypePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['assessments.view_all', 'assessments.manage', 'assessments.create'])
            || $user->hasRole('teacher');
    }

    public function view(User $user, AssessmentType $assessmentType): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyPermission(['assessments.create', 'assessments.view_all', 'academic_years.manage']);
    }
}
