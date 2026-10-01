<?php
namespace App\Policies;
use App\Models\User;
use App\Models\AttendanceSession;

class AttendanceSessionPolicy
{
    public function viewAny(User $user)
    {
        return $user->hasPermission('attendance.take') || $user->hasPermission('attendance.view_all');
    }

    public function view(User $user, AttendanceSession $session)
    {
        if ($user->hasPermission('attendance.view_all')) return true;
        if ($user->hasPermission('attendance.take') && $user->teacherProfile) {
            return $session->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }
        return false;
    }

    public function create(User $user)
    {
        return $user->hasPermission('attendance.take') || $user->hasPermission('attendance.override_lock');
    }

    public function update(User $user, AttendanceSession $session)
    {
        if ($user->hasPermission('attendance.override_lock')) return true;
        if ($user->hasPermission('attendance.take') && $user->teacherProfile) {
            return $session->teacherAssignment->teacher_profile_id === $user->teacherProfile->id;
        }
        return false;
    }
}