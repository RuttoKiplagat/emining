<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendance;

use App\Enums\AttendanceStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkUpdateAttendanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'records' => ['required', 'array', 'min:1'],
            'records.*.student_profile_id' => ['required', 'integer', 'distinct', 'exists:student_profiles,id'],
            'records.*.status' => ['required', 'string', Rule::in(AttendanceStatus::values())],
            'records.*.remarks' => ['nullable', 'string', 'max:255'],
            'override_reason' => ['nullable', 'string', 'min:5', 'max:500'],
        ];
    }
}
