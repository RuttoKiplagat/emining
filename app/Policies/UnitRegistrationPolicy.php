<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\UnitRegistration;
use App\Models\User;

class UnitRegistrationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['registrations.view_all', 'registrations.manage', 'registrations.register_own']);
    }

    public function view(User $user, UnitRegistration $unitRegistration): bool
    {
        if ($user->hasAnyPermission(['registrations.view_all', 'registrations.manage'])) {
            return true;
        }
        if ($user->hasPermission('registrations.register_own') && $user->studentProfile && $user->studentProfile->id === $unitRegistration->student_profile_id) {
            return true;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasAnyPermission(['registrations.register_own', 'registrations.manage']);
    }

    public function update(User $user, UnitRegistration $unitRegistration): bool
    {
        if ($user->hasPermission('registrations.manage')) {
            return true;
        }
        if (
            $user->hasPermission('registrations.register_own')
            && in_array($unitRegistration->status, ['draft', 'rejected'], true)
            && $user->studentProfile
            && $user->studentProfile->id === $unitRegistration->student_profile_id
        ) {
            return true;
        }

        return false;
    }

    public function submit(User $user, UnitRegistration $unitRegistration): bool
    {
        if ($user->hasPermission('registrations.manage')) {
            return true;
        }
        if (
            $user->hasPermission('registrations.register_own')
            && $unitRegistration->status === 'draft'
            && $user->studentProfile
            && $user->studentProfile->id === $unitRegistration->student_profile_id
        ) {
            return true;
        }

        return false;
    }

    public function approve(User $user, UnitRegistration $unitRegistration): bool
    {
        return $user->hasPermission('registrations.manage');
    }

    public function reject(User $user, UnitRegistration $unitRegistration): bool
    {
        return $user->hasPermission('registrations.manage');
    }

    public function updateStatus(User $user, UnitRegistration $unitRegistration): bool
    {
        return $user->hasPermission('registrations.manage');
    }

    public function delete(User $user, UnitRegistration $unitRegistration): bool
    {
        return $user->hasPermission('registrations.manage');
    }
}
