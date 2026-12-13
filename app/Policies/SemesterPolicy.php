<?php

namespace App\Policies;

use App\Models\Semester;
use App\Models\User;

class SemesterPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['semesters.view', 'registrations.register_own']);
    }

    public function view(User $user, Semester $semester): bool
    {
        return $user->hasAnyPermission(['semesters.view', 'registrations.register_own']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('semesters.manage');
    }

    public function update(User $user, Semester $semester): bool
    {
        return $user->hasPermission('semesters.manage');
    }

    public function delete(User $user, Semester $semester): bool
    {
        return $user->hasPermission('semesters.manage');
    }

    public function restore(User $user, Semester $semester): bool
    {
        return $user->hasPermission('semesters.manage');
    }

    public function forceDelete(User $user, Semester $semester): bool
    {
        return $user->hasPermission('semesters.manage');
    }
}
