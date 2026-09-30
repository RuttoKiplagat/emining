<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255', 'unique:departments,code,' . $this->route('department')->id],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'head_of_department_id' => ['nullable', 'exists:users,id'],
            'is_active' => ['boolean'],
        ];
    }
}