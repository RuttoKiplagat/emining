<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\EnrollmentStatus;
use App\Models\StudentEnrollment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStudentEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StudentEnrollment::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'student_profile_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'program_id' => ['required', 'integer', 'exists:programs,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'intake_id' => ['nullable', 'integer', 'exists:intakes,id'],
            'status' => ['nullable', 'string', Rule::in(EnrollmentStatus::values())],
            'enrollment_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
