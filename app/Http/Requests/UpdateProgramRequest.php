<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'department_id' => ['required', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:255', 'unique:programs,code,' . $this->route('program')->id],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'duration_months' => ['required', 'integer', 'min:1'],
            'level' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }
}