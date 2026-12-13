<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ClassGroup;
use App\Models\User;

class ClassGroupPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('classes.view') || $user->hasPermission('classes.manage');
    }

    public function view(User $user, ClassGroup $classGroup): bool
    {
        return $user->hasPermission('classes.view') || $user->hasPermission('classes.manage');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('classes.manage');
    }

    public function update(User $user, ClassGroup $classGroup): bool
    {
        return $user->hasPermission('classes.manage');
    }

    public function delete(User $user, ClassGroup $classGroup): bool
    {
        return $user->hasPermission('classes.manage');
    }
}
