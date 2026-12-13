<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\InvoiceStatus;
use App\Models\Invoice;
use App\Models\User;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasPermission('finance.view_all');
    }

    public function view(User $user, Invoice $invoice): bool
    {
        if ($user->hasPermission('finance.view_all')) {
            return true;
        }

        if ($user->hasPermission('finance.view_own')) {
            return $user->studentProfile !== null
                && (int) $user->studentProfile->id === (int) $invoice->student_profile_id
                && $invoice->status !== InvoiceStatus::DRAFT->value;
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('finance.manage_invoices');
    }

    public function generate(User $user): bool
    {
        return $user->hasPermission('finance.manage_invoices');
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('finance.manage_invoices');
    }

    public function issue(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('finance.manage_invoices');
    }

    public function cancel(User $user, Invoice $invoice): bool
    {
        return $user->hasPermission('finance.manage_invoices');
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return false;
    }
}
