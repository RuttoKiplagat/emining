<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SupplementarySpecialExam;
use App\Models\User;

class SupplementarySpecialExamPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission([
            'exams.view',
            'exams.view_all',
            'examinations.view_all',
            'exams.manage_papers',
            'examinations.manage',
            'examinations.approve_results',
            'results.view_all',
            'results.process',
            'results.approve',
            'results.publish',
        ]);
    }

    public function view(User $user, SupplementarySpecialExam $record): bool
    {
        if ($this->viewAny($user)) {
            return true;
        }

        if ($user->hasRole('student') && $user->hasPermission('results.view_own')) {
            $record->loadMissing('studentProfile:id,user_id');

            return $record->studentProfile && (int) $record->studentProfile->user_id === (int) $user->id;
        }

        return false;
    }

    public function registerSupplementary(User $user): bool
    {
        return $user->hasAnyPermission([
            'exams.manage_papers',
            'examinations.manage',
            'examinations.approve_results',
            'results.process',
        ]);
    }

    public function requestSpecial(User $user): bool
    {
        if ($this->registerSupplementary($user)) {
            return true;
        }

        return $user->hasRole('student') && $user->hasPermission('results.view_own');
    }

    public function decide(User $user): bool
    {
        return $user->hasAnyPermission([
            'exams.manage_papers',
            'examinations.manage',
            'examinations.approve_results',
            'results.approve',
        ]);
    }

    public function schedule(User $user): bool
    {
        return $user->hasAnyPermission([
            'exams.manage_papers',
            'examinations.manage',
        ]);
    }

    public function calculateRevision(User $user): bool
    {
        return $user->hasPermission('results.process');
    }

    public function approveRevision(User $user): bool
    {
        return $user->hasPermission('results.approve');
    }

    public function publishRevision(User $user): bool
    {
        return $user->hasPermission('results.publish');
    }
}
