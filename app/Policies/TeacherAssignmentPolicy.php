<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TeacherAssignment;
use App\Models\User;

class TeacherAssignmentPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->hasAnyPermission(['teacher_assignments.view', 'teacher_assignments.manage'])) {
            return true;
        }

        // Teachers may list their own scoped assignments (e.g. Take Attendance dropdown)
        return $user->hasRole('teacher') && $user->teacherProfile !== null;
    }

    public function view(User $user, TeacherAssignment $teacherAssignment): bool
    {
        if ($user->hasAnyPermission(['teacher_assignments.view', 'teacher_assignments.manage'])) {
            return true;
        }

        return $user->hasRole('teacher')
            && $user->teacherProfile !== null
            && (int) $user->teacherProfile->id === (int) $teacherAssignment->teacher_profile_id;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('teacher_assignments.manage');
    }

    public function update(User $user, TeacherAssignment $teacherAssignment): bool
    {
        return $user->hasPermission('teacher_assignments.manage');
    }

    public function delete(User $user, TeacherAssignment $teacherAssignment): bool
    {
        return $user->hasPermission('teacher_assignments.manage');
    }
}
