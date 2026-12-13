<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\UnitRegistration;
use Illuminate\Foundation\Http\FormRequest;

class StoreUnitRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', UnitRegistration::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'student_profile_id' => ['required', 'integer', 'exists:student_profiles,id'],
            'academic_year_id' => ['required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['required', 'integer', 'exists:semesters,id'],
            'unit_ids' => ['required', 'array', 'min:1'],
            'unit_ids.*' => ['integer', 'exists:units,id'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'auto_approve' => ['nullable', 'boolean'],
        ];
    }
}
