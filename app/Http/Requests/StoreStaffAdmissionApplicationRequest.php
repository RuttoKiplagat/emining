<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AdmissionApplication;

class StoreStaffAdmissionApplicationRequest extends StoreAdmissionApplicationRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', AdmissionApplication::class);
    }
}
