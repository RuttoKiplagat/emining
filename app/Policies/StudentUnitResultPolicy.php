<?php

namespace App\Policies;

use App\Models\User;
use App\Models\StudentUnitResult;

class StudentUnitResultPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('results.view_all');
    }

    public function process(User $user): bool
    {
        return $user->hasPermission('results.process');
    }
}
