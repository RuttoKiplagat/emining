<?php

namespace App\Policies;

use App\Models\Unit;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class UnitPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('units.view') || $user->hasPermission('units.manage');
    }

    public function view(User $user, Unit $unit): bool
    {
        return $user->hasPermission('units.view') || $user->hasPermission('units.manage');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('units.manage');
    }

    public function update(User $user, Unit $unit): bool
    {
        return $user->hasPermission('units.manage');
    }

    public function delete(User $user, Unit $unit): bool
    {
        return $user->hasPermission('units.manage');
    }

    public function restore(User $user, Unit $unit): bool
    {
        return $user->hasPermission('units.manage');
    }

    public function forceDelete(User $user, Unit $unit): bool
    {
        return $user->hasPermission('units.manage');
    }
}