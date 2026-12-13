<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateClassGroupStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $classGroup = $this->route('classGroup');
        return $classGroup ? ($this->user()?->can('update', $classGroup) ?? false) : false;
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
            'is_active.required' => 'Class status (is_active) is required.',
            'is_active.boolean' => 'Class status must be true or false.',
        ];
    }
}
