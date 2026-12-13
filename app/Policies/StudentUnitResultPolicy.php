<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StudentUnitResult;
use App\Models\User;

class StudentUnitResultPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.view_all');
    }

    public function view(User $user, StudentUnitResult $result): bool
    {
        if ($user->isSuperAdmin() || $user->hasPermission('results.view_all')) {
            return true;
        }

        if ($user->hasRole('student') && $user->hasPermission('results.view_own')) {
            return (bool) $result->is_published
                && (int) ($user->studentProfile?->id ?? 0) === (int) $result->student_profile_id;
        }

        return false;
    }

    public function process(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.process');
    }

    public function approve(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.approve');
    }

    public function publish(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.publish');
    }

    public function overrideLock(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.override_lock');
    }

    public function withdraw(User $user): bool
    {
        return $this->overrideLock($user);
    }

    public function freeze(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('results.freeze');
    }

    public function unfreeze(User $user): bool
    {
        return $user->isSuperAdmin() || ($user->hasPermission('results.freeze') && $user->hasPermission('results.override_lock'));
    }
}
