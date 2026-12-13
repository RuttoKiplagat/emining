<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateDepartmentStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $department = $this->route('department');
        return $department ? ($this->user()?->can('update', $department) ?? false) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'is_active.required' => 'Department status (is_active) is required.',
            'is_active.boolean' => 'Department status must be true or false.',
        ];
    }
}
