<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateSemesterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $semester = $this->route('semester');
        $id = is_object($semester) ? $semester->id : $semester;

        return [
            'academic_year_id' => ['required', 'exists:academic_years,id'],
            'code' => ['required', 'string', 'max:255', Rule::unique('semesters', 'code')->ignore($id)->withoutTrashed()],
            'name' => ['required', 'string', 'max:255'],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'is_active' => ['boolean'],
            'is_current' => ['boolean'],
        ];
    }
}