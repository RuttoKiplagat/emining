<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Announcement;
use App\Models\User;

class AnnouncementPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['notifications.broadcast', 'notifications.manage_templates']);
    }

    public function manage(User $user, ?Announcement $announcement = null): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('notifications.broadcast');
    }
}
