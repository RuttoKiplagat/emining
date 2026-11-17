<?php

namespace App\Policies;

use App\Models\User;

class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('finance.view_all');
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('finance.record_payment');
    }
}
