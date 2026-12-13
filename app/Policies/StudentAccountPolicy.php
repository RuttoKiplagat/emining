<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StudentAccount;
use App\Models\User;

class StudentAccountPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['finance.view_all', 'finance.manage_accounts']);
    }

    public function view(User $user, StudentAccount $account): bool
    {
        if ($user->hasAnyPermission(['finance.view_all', 'finance.manage_accounts'])) {
            return true;
        }

        if ($user->hasPermission('finance.view_own')) {
            return $user->studentProfile !== null
                && (int) $user->studentProfile->id === (int) $account->student_profile_id;
        }

        return false;
    }

    public function manage(User $user): bool
    {
        return $user->hasPermission('finance.manage_accounts');
    }

    public function recalculate(User $user, StudentAccount $account): bool
    {
        return $user->hasPermission('finance.manage_accounts');
    }

    public function updateStatus(User $user, StudentAccount $account): bool
    {
        return $user->hasPermission('finance.manage_accounts');
    }
}
