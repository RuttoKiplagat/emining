<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\NotificationTemplate;
use App\Models\User;

class NotificationTemplatePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->isSuperAdmin() || $user->hasAnyPermission(['notifications.manage_templates', 'notifications.broadcast']);
    }

    public function manage(User $user, ?NotificationTemplate $template = null): bool
    {
        return $user->isSuperAdmin() || $user->hasPermission('notifications.manage_templates');
    }
}
