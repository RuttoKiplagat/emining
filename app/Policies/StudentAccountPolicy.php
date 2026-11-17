<?php

namespace App\Policies;

use App\Models\User;
use App\Models\StudentAccount;
use App\Models\StudentProfile;

class StudentAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('finance.view_all');
    }

    public function view(User $user, StudentAccount $account): bool
    {
        if ($user->hasPermission('finance.view_all')) {
            return true;
        }
        if ($user->hasPermission('finance.view_own')) {
            return $user->studentProfile && $user->studentProfile->id === $account->student_profile_id;
        }
        return false;
    }
}
