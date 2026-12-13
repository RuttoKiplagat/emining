<?php

namespace App\Policies;

use App\Models\Assessment;
use App\Models\User;

class AssessmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['assessments.view_all', 'assessments.manage', 'assessments.create']);
    }

    public function view(User $user, Assessment $assessment): bool
    {
        if ($user->hasPermission('assessments.view_all')) {
            return true;
        }

        if ($user->hasPermission('assessments.manage') && $user->teacherProfile) {
            return $assessment->teacherAssignment?->teacher_profile_id === $user->teacherProfile->id;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasAnyPermission(['assessments.create', 'assessments.manage']);
    }

    public function update(User $user, Assessment $assessment): bool
    {
        $isActiveAssignment = $assessment->teacherAssignment?->isActive() ?? false;

        if ($user->hasPermission('assessments.update')) {
            return $isActiveAssignment || $user->isSuperAdmin();
        }

        if ($user->hasPermission('assessments.manage') && $user->teacherProfile) {
            return $assessment->teacherAssignment?->teacher_profile_id === $user->teacherProfile->id
                && $isActiveAssignment;
        }

        return false;
    }

    public function score(User $user, Assessment $assessment): bool
    {
        $isActiveAssignment = $assessment->teacherAssignment?->isActive() ?? false;

        if ($user->hasPermission('assessments.score_all')) {
            return $isActiveAssignment || $user->isSuperAdmin();
        }

        if ($user->hasPermission('assessments.manage') && $user->teacherProfile) {
            return $assessment->teacherAssignment?->teacher_profile_id === $user->teacherProfile->id
                && $isActiveAssignment;
        }

        return false;
    }
}
