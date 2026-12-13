<?php

namespace App\Policies;

use App\Models\AcademicYear;
use App\Models\User;

class AcademicYearPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['academic_years.view', 'registrations.register_own']);
    }

    public function view(User $user, AcademicYear $academicYear): bool
    {
        return $user->hasAnyPermission(['academic_years.view', 'registrations.register_own']);
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('academic_years.manage');
    }

    public function update(User $user, AcademicYear $academicYear): bool
    {
        return $user->hasPermission('academic_years.manage');
    }

    public function delete(User $user, AcademicYear $academicYear): bool
    {
        return $user->hasPermission('academic_years.manage');
    }

    public function restore(User $user, AcademicYear $academicYear): bool
    {
        return $user->hasPermission('academic_years.manage');
    }

    public function forceDelete(User $user, AcademicYear $academicYear): bool
    {
        return $user->hasPermission('academic_years.manage');
    }
}
