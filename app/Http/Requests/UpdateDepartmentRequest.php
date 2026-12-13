<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $department = $this->route('department');
        return $department ? ($this->user()?->can('update', $department) ?? false) : false;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        if ($this->has('code') && is_string($this->input('code'))) {
            $merged['code'] = strtoupper(trim($this->input('code')));
        }
        if ($this->has('name') && is_string($this->input('name'))) {
            $merged['name'] = trim($this->input('name'));
        }
        if ($this->has('description') && is_string($this->input('description'))) {
            $trimmedDesc = trim($this->input('description'));
            $merged['description'] = $trimmedDesc === '' ? null : $trimmedDesc;
        }
        if (!empty($merged)) {
            $this->merge($merged);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $dept = $this->route('department');
        $id = is_object($dept) ? $dept->id : $dept;

        return [
            'code' => [
                'required',
                'string',
                'min:2',
                'max:50',
                'regex:/^[A-Z0-9][A-Z0-9_\-\s]*$/',
                Rule::unique('departments', 'code')->ignore($id),
            ],
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'head_of_department_id' => ['nullable', 'integer', 'exists:users,id'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Department code is required.',
            'code.min' => 'Department code must be at least 2 characters.',
            'code.max' => 'Department code must not exceed 50 characters.',
            'code.regex' => 'Department code may only contain letters, numbers, hyphens, underscores, or spaces.',
            'code.unique' => 'This department code is already in use by another department.',
            'name.required' => 'Department name is required.',
            'name.min' => 'Department name must be at least 2 characters.',
        ];
    }
}
