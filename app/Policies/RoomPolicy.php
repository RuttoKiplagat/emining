<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Room;
use App\Models\User;

class RoomPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin()
            || $user->hasAnyPermission([
                'rooms.manage',
                'timetable.manage',
                'timetable.view',
                'exams.manage_papers',
                'examinations.manage',
                'examinations.view_all',
            ]);
    }

    public function view(User $user, Room $room): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($user->isSuperAdmin() || $user->hasAnyPermission(['rooms.manage', 'timetable.manage', 'exams.manage_papers', 'examinations.manage'])) {
            return true;
        }

        return (bool) $room->is_active;
    }

    public function create(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('rooms.manage');
    }

    public function update(User $user, Room $room): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('rooms.manage');
    }

    public function delete(User $user, Room $room): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('rooms.manage');
    }
}
