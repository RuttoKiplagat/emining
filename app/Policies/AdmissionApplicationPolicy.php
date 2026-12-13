<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AdmissionApplication;
use App\Models\User;

class AdmissionApplicationPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('admissions.view');
    }

    public function view(User $user, AdmissionApplication $application): bool
    {
        return $user->hasPermission('admissions.view');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('admissions.manage');
    }

    public function update(User $user, AdmissionApplication $application): bool
    {
        return $user->hasPermission('admissions.manage');
    }

    public function review(User $user, AdmissionApplication $application): bool
    {
        return $user->hasAnyPermission(['admissions.manage', 'admissions.admit']);
    }

    public function decide(User $user, AdmissionApplication $application): bool
    {
        return $user->hasPermission('admissions.admit');
    }

    public function convert(User $user, AdmissionApplication $application): bool
    {
        return $user->hasPermission('admissions.admit');
    }
}
