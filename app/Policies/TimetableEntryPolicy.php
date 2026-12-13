<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TimetableEntry;
use App\Models\User;

class TimetableEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['timetable.manage', 'timetable.view']);
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('timetable.manage');
    }

    public function update(User $user, TimetableEntry $entry): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('timetable.manage');
    }

    public function delete(User $user, TimetableEntry $entry): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('timetable.manage');
    }

    public function publish(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['timetable.publish', 'timetable.manage']);
    }

    public function manageAvailability(User $user, ?int $teacherProfileId = null): bool
    {
        if ($user->isSuperAdmin() || $user->hasAnyPermission(['timetable.manage', 'teacher_assignments.manage'])) {
            return true;
        }

        if ($teacherProfileId !== null && $user->hasRole('teacher') && $user->teacherProfile) {
            return (int) $user->teacherProfile->id === $teacherProfileId;
        }

        return false;
    }
}
