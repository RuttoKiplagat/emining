<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\FeeStructure;
use App\Models\User;

class FeeStructurePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['finance.view_all', 'finance.manage_structures']);
    }

    public function view(User $user, FeeStructure $feeStructure): bool
    {
        return $user->hasAnyPermission(['finance.view_all', 'finance.manage_structures']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }

    public function update(User $user, FeeStructure $feeStructure): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }

    public function updateStatus(User $user, FeeStructure $feeStructure): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }

    public function delete(User $user, FeeStructure $feeStructure): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }

    public function manage(User $user): bool
    {
        return $user->hasPermission('finance.manage_structures');
    }
}
