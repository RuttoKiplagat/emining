<?php

namespace App\Policies;

use App\Models\Program;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class ProgramPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('programs.view') || $user->hasPermission('programs.manage');
    }

    public function view(User $user, Program $program): bool
    {
        return $user->hasPermission('programs.view') || $user->hasPermission('programs.manage');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('programs.manage');
    }

    public function update(User $user, Program $program): bool
    {
        return $user->hasPermission('programs.manage');
    }

    public function delete(User $user, Program $program): bool
    {
        return $user->hasPermission('programs.manage');
    }

    public function restore(User $user, Program $program): bool
    {
        return $user->hasPermission('programs.manage');
    }

    public function forceDelete(User $user, Program $program): bool
    {
        return $user->hasPermission('programs.manage');
    }
}