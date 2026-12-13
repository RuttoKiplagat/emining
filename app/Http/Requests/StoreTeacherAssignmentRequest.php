<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\TeacherAssignmentStatus;
use App\Models\TeacherAssignment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTeacherAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', TeacherAssignment::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'teacher_profile_id' => ['required', 'integer', 'exists:teacher_profiles,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'class_group_id' => ['required', 'integer', 'exists:classes,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'status' => ['nullable', 'string', Rule::in(TeacherAssignmentStatus::values())],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
