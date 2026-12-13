<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;

class PaymentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('finance.view_all');
    }

    public function view(User $user, Payment $payment): bool
    {
        if ($user->hasPermission('finance.view_all')) {
            return true;
        }

        if ($user->hasPermission('finance.view_own')) {
            return $user->studentProfile !== null
                && (int) $user->studentProfile->id === (int) $payment->student_profile_id
                && $payment->status === PaymentStatus::COMPLETED->value;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('finance.record_payment');
    }

    public function allocate(User $user, Payment $payment): bool
    {
        return $user->hasPermission('finance.record_payment');
    }

    public function issueReceipt(User $user, Payment $payment): bool
    {
        if ($user->hasAnyPermission(['finance.issue_receipt', 'finance.view_all'])) {
            return true;
        }

        if ($user->hasPermission('finance.view_own')) {
            return $user->studentProfile !== null
                && (int) $user->studentProfile->id === (int) $payment->student_profile_id
                && $payment->status === PaymentStatus::COMPLETED->value;
        }

        return false;
    }

    public function update(User $user, Payment $payment): bool
    {
        return false;
    }

    public function delete(User $user, Payment $payment): bool
    {
        return false;
    }

    public function refund(User $user, Payment $payment): bool
    {
        return false;
    }
}
