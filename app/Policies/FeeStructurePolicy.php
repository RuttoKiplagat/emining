<?php

namespace App\Policies;

use App\Models\User;
use App\Models\FeeStructure;

class FeeStructurePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('finance.view_all');
    }

    public function manage(User $user): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }
}
