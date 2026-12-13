<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

class DocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->is_active;
    }

    public function view(User $user, Document $document): bool
    {
        if ((int) $document->user_id > 0 && (int) $document->user_id === (int) $user->id) {
            return true;
        }

        if ($user->hasPermission('documents.view_all')) {
            return true;
        }

        return $document->admission_application_id !== null && $user->hasPermission('admissions.view');
    }

    public function download(User $user, Document $document): bool
    {
        return $this->view($user, $document);
    }

    public function verify(User $user, Document $document): bool
    {
        if ($user->hasPermission('documents.verify')) {
            return true;
        }

        return $document->admission_application_id !== null
            && $user->hasAnyPermission(['admissions.manage', 'admissions.admit']);
    }

    public function replace(User $user, Document $document): bool
    {
        $isVerified = $document->is_verified || $document->verification_status === 'verified';

        if ((int) $document->user_id > 0 && (int) $document->user_id === (int) $user->id) {
            if (! $isVerified) {
                return true;
            }

            return $user->hasAnyPermission(['documents.manage', 'admissions.manage']);
        }

        if ($user->hasPermission('documents.manage')) {
            return true;
        }

        return $document->admission_application_id !== null && $user->hasPermission('admissions.manage');
    }

    public function delete(User $user, Document $document): bool
    {
        $isVerified = $document->is_verified || $document->verification_status === 'verified';

        if ((int) $document->user_id > 0 && (int) $document->user_id === (int) $user->id) {
            if (! $isVerified) {
                return true;
            }

            return $user->hasPermission('documents.delete');
        }

        return $user->hasPermission('documents.delete');
    }
}
