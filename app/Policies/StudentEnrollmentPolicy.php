<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\StudentEnrollment;
use App\Models\User;

class StudentEnrollmentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['enrollments.view', 'enrollments.manage', 'students.view_own']);
    }

    public function view(User $user, StudentEnrollment $enrollment): bool
    {
        if ($user->hasAnyPermission(['enrollments.view', 'enrollments.manage'])) {
            return true;
        }

        return $user->hasPermission('students.view_own')
            && $user->studentProfile !== null
            && (int) $user->studentProfile->id === (int) $enrollment->student_profile_id;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('enrollments.manage');
    }

    public function update(User $user, StudentEnrollment $enrollment): bool
    {
        return $user->hasPermission('enrollments.manage');
    }

    public function delete(User $user, StudentEnrollment $enrollment): bool
    {
        return $user->hasPermission('enrollments.manage');
    }
}
