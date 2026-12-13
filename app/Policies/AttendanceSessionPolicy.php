<?php

namespace App\Policies;

use App\Models\AttendanceSession;
use App\Models\User;

class AttendanceSessionPolicy
{
    public function viewAny(User $user)
    {
        return $user->hasAnyPermission(['attendance.take', 'attendance.record', 'attendance.view_all']);
    }

    public function view(User $user, AttendanceSession $session)
    {
        if ($user->hasPermission('attendance.view_all')) {
            return true;
        }
        if ($user->hasAnyPermission(['attendance.take', 'attendance.record']) && $user->teacherProfile) {
            return $session->teacherAssignment
                && $session->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }

        return false;
    }

    public function create(User $user)
    {
        return $user->hasAnyPermission(['attendance.take', 'attendance.record', 'attendance.override_lock']);
    }

    public function update(User $user, AttendanceSession $session)
    {
        if ($user->hasPermission('attendance.override_lock')) {
            return true;
        }
        if ($user->hasAnyPermission(['attendance.take', 'attendance.record']) && $user->teacherProfile) {
            return $session->teacherAssignment
                && $session->teacherAssignment->teacher_profile_id === $user->teacherProfile->id
                && $session->teacherAssignment->isActive();
        }

        return false;
    }
}
