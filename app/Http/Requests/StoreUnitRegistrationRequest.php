<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreUnitRegistrationRequest extends FormRequest
{
    public function authorize() { return true; }
    public function rules()
    {
        return [
            'student_profile_id' => 'required|exists:student_profiles,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'semester_id' => 'required|exists:semesters,id',
            'unit_ids' => 'required|array',
            'unit_ids.*' => 'exists:units,id',
        ];
    }
}