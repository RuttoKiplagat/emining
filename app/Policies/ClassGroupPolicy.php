<?php

namespace App\Policies;

use App\Models\ClassGroup;
use App\Models\User;

class ClassGroupPolicy
{
    public function viewAny(User $user) { return $user->hasPermission('classes.view'); }
    public function view(User $user, ClassGroup $classGroup) { return $user->hasPermission('classes.view'); }
    public function create(User $user) { return $user->hasPermission('classes.manage'); }
    public function update(User $user, ClassGroup $classGroup) { return $user->hasPermission('classes.manage'); }
    public function delete(User $user, ClassGroup $classGroup) { return $user->hasPermission('classes.manage'); }
}