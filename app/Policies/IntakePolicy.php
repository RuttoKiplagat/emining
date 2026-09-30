<?php

namespace App\Policies;

use App\Models\Intake;
use App\Models\User;
use Illuminate\Auth\Access\Response;

class IntakePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('intakes.view');
    }

    public function view(User $user, Intake $intake): bool
    {
        return $user->can('intakes.view');
    }

    public function create(User $user): bool
    {
        return $user->can('intakes.manage');
    }

    public function update(User $user, Intake $intake): bool
    {
        return $user->can('intakes.manage');
    }

    public function delete(User $user, Intake $intake): bool
    {
        return $user->can('intakes.manage');
    }

    public function restore(User $user, Intake $intake): bool
    {
        return $user->can('intakes.manage');
    }

    public function forceDelete(User $user, Intake $intake): bool
    {
        return $user->can('intakes.manage');
    }
}