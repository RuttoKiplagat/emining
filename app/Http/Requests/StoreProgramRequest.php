<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Program::class) ?? false;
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
        if ($this->has('level') && is_string($this->input('level'))) {
            $merged['level'] = trim($this->input('level'));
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
        return [
            'department_id' => [
                'required',
                'integer',
                Rule::exists('departments', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'code' => [
                'required',
                'string',
                'min:2',
                'max:50',
                'regex:/^[A-Z0-9][A-Z0-9_\-\s]*$/',
                Rule::unique('programs', 'code'),
            ],
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'duration_months' => ['required', 'integer', 'min:1', 'max:120'],
            'level' => ['required', 'string', 'min:2', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'department_id.required' => 'Department assignment is required.',
            'department_id.integer' => 'Selected department is invalid.',
            'department_id.exists' => 'Selected department does not exist or is inactive.',
            'code.required' => 'Program code is required.',
            'code.min' => 'Program code must be at least 2 characters.',
            'code.max' => 'Program code must not exceed 50 characters.',
            'code.regex' => 'Program code may only contain letters, numbers, hyphens, underscores, or spaces.',
            'code.unique' => 'This program code is already in use.',
            'name.required' => 'Program name is required.',
            'name.min' => 'Program name must be at least 2 characters.',
            'duration_months.required' => 'Program duration is required.',
            'duration_months.integer' => 'Program duration must be a whole number of months.',
            'duration_months.min' => 'Program duration must be at least 1 month.',
            'duration_months.max' => 'Program duration must not exceed 120 months.',
            'level.required' => 'Qualification level is required.',
            'level.min' => 'Qualification level must be at least 2 characters.',
        ];
    }
}
