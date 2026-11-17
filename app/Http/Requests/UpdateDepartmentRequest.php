<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $dept = $this->route('department');
        $id = is_object($dept) ? $dept->id : $dept;

        return [
            'code' => ['required', 'string', 'max:255', Rule::unique('departments', 'code')->ignore($id)->withoutTrashed()],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'head_of_department_id' => ['nullable', 'exists:users,id'],
            'is_active' => ['boolean'],
        ];
    }
}