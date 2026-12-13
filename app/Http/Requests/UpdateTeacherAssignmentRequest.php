<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\TeacherAssignmentStatus;
use App\Models\TeacherAssignment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTeacherAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $assignment = $this->route('teacher_assignment');
        if ($assignment instanceof TeacherAssignment) {
            return $this->user()?->can('update', $assignment) ?? false;
        }

        return $this->user()?->can('create', TeacherAssignment::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'teacher_profile_id' => ['sometimes', 'required', 'integer', 'exists:teacher_profiles,id'],
            'unit_id' => ['sometimes', 'required', 'integer', 'exists:units,id'],
            'class_group_id' => ['sometimes', 'required', 'integer', 'exists:classes,id'],
            'academic_year_id' => ['sometimes', 'required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['sometimes', 'required', 'integer', 'exists:semesters,id'],
            'status' => ['sometimes', 'required', 'string', Rule::in(TeacherAssignmentStatus::values())],
            'notes' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
