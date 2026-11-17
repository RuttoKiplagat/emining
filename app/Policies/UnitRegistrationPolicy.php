<?php

namespace App\Policies;

use App\Models\UnitRegistration;
use App\Models\User;

class UnitRegistrationPolicy
{
    public function viewAny(User $user) { 
        return $user->hasPermission('registrations.view_all') || $user->hasPermission('registrations.register_own'); 
    }
    public function view(User $user, UnitRegistration $unitRegistration) {
        if ($user->hasPermission('registrations.view_all')) return true;
        if ($user->hasPermission('registrations.register_own') && $user->studentProfile && $user->studentProfile->id === $unitRegistration->student_profile_id) return true;
        return false;
    }
    public function create(User $user) { return $user->hasPermission('registrations.register_own') || $user->hasPermission('registrations.manage'); }
    public function update(User $user, UnitRegistration $unitRegistration) {
        if ($user->hasPermission('registrations.manage')) return true;
        if ($user->hasPermission('registrations.register_own') && $unitRegistration->status === 'draft' && $user->studentProfile && $user->studentProfile->id === $unitRegistration->student_profile_id) return true;
        return false;
    }
    public function submit(User $user, UnitRegistration $unitRegistration) {
        if ($user->hasPermission('registrations.manage')) return true;
        if ($user->hasPermission('registrations.register_own') && $unitRegistration->status === 'draft' && $user->studentProfile && $user->studentProfile->id === $unitRegistration->student_profile_id) return true;
        return false;
    }
    public function approve(User $user, UnitRegistration $unitRegistration) { return $user->hasPermission('registrations.manage'); }
    public function reject(User $user, UnitRegistration $unitRegistration) { return $user->hasPermission('registrations.manage'); }
    public function delete(User $user, UnitRegistration $unitRegistration) { return $user->hasPermission('registrations.manage'); }
}