<?php

namespace App\Policies;

use App\Models\Assessment;
use App\Models\User;

class AssessmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('assessments.view_all') || $user->hasRole('teacher');
    }

    public function view(User $user, Assessment $assessment): bool
    {
        if ($user->hasPermission('assessments.view_all')) return true;
        
        if ($user->hasRole('teacher') && $user->teacherProfile) {
            return $assessment->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }
        
        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('assessments.create') || $user->hasRole('teacher');
    }

    public function update(User $user, Assessment $assessment): bool
    {
        if ($user->hasPermission('assessments.update')) return true;
        
        if ($user->hasRole('teacher') && $user->teacherProfile) {
            return $assessment->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }
        
        return false;
    }

    public function score(User $user, Assessment $assessment): bool
    {
        if ($user->hasPermission('assessments.score_all')) return true;
        
        if ($user->hasRole('teacher') && $user->teacherProfile) {
            return $assessment->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }
        
        return false;
    }
}
