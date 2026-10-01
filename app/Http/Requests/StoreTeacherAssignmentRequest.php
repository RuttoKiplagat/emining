<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreTeacherAssignmentRequest extends FormRequest
{
    public function authorize() { return true; }
    public function rules()
    {
        return [
            'teacher_profile_id' => 'required|exists:teacher_profiles,id',
            'unit_id' => 'required|exists:units,id',
            'class_group_id' => 'required|exists:classes,id',
            'academic_year_id' => 'required|exists:academic_years,id',
            'semester_id' => 'required|exists:semesters,id',
        ];
    }
}