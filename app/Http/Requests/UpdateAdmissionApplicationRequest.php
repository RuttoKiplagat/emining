<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAdmissionApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $application = $this->route('application');

        return $application !== null && (bool) $this->user()?->can('update', $application);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'first_name' => ['sometimes', 'required', 'string', 'max:100'],
            'last_name' => ['sometimes', 'required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['sometimes', 'required', 'string', 'max:50'],
            'alternative_phone' => ['nullable', 'string', 'max:50'],
            'dob' => ['sometimes', 'required', 'date', 'before:today'],
            'gender' => ['sometimes', 'required', Rule::in(['Male', 'Female', 'Other'])],
            'national_id' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'previous_institution' => ['nullable', 'string', 'max:200'],
            'highest_qualification' => ['nullable', 'string', 'max:150'],
            'qualification_year' => ['nullable', 'integer', 'min:1950', 'max:'.((int) date('Y') + 1)],
            'qualification_grade' => ['nullable', 'string', 'max:50'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone' => ['nullable', 'string', 'max:50'],
            'guardian_email' => ['nullable', 'email', 'max:150'],
            'program_id' => ['sometimes', 'required', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'intake_id' => ['sometimes', 'required', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'academic_year_id' => ['nullable', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'class_group_id' => ['nullable', 'integer', Rule::exists('classes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'remarks' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
