<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\EnrollmentStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStudentEnrollmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $enrollment = $this->route('enrollment');

        return $enrollment ? ($this->user()?->can('update', $enrollment) ?? false) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'program_id' => ['sometimes', 'required', 'integer', 'exists:programs,id'],
            'class_group_id' => ['sometimes', 'nullable', 'integer', 'exists:classes,id'],
            'academic_year_id' => ['sometimes', 'required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['sometimes', 'nullable', 'integer', 'exists:semesters,id'],
            'intake_id' => ['sometimes', 'nullable', 'integer', 'exists:intakes,id'],
            'status' => ['sometimes', 'required', 'string', Rule::in(EnrollmentStatus::values())],
            'enrollment_date' => ['sometimes', 'nullable', 'date'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
