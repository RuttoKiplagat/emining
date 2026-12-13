<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\ClassGroup;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreClassGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', ClassGroup::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        $merged = [];
        if ($this->has('code') && is_string($this->input('code'))) {
            $trimmedCode = strtoupper(trim($this->input('code')));
            $merged['code'] = $trimmedCode === '' ? null : $trimmedCode;
        }
        if ($this->has('name') && is_string($this->input('name'))) {
            $merged['name'] = trim($this->input('name'));
        }
        if ($this->has('description') && is_string($this->input('description'))) {
            $trimmedDesc = trim($this->input('description'));
            $merged['description'] = $trimmedDesc === '' ? null : $trimmedDesc;
        }
        if ($this->has('intake_id') && $this->input('intake_id') === '') {
            $merged['intake_id'] = null;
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
            'code' => [
                'nullable',
                'string',
                'min:2',
                'max:50',
                'regex:/^[A-Z0-9][A-Z0-9_\-\/\s]*$/',
                Rule::unique('classes', 'code'),
            ],
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'program_id' => [
                'required',
                'integer',
                Rule::exists('programs', 'id')
                    ->whereNull('deleted_at')
                    ->where('is_active', true),
            ],
            'academic_year_id' => [
                'required',
                'integer',
                Rule::exists('academic_years', 'id')->whereNull('deleted_at'),
            ],
            'semester_id' => [
                'required',
                'integer',
                Rule::exists('semesters', 'id')->whereNull('deleted_at'),
            ],
            'intake_id' => [
                'nullable',
                'integer',
                Rule::exists('intakes', 'id')->whereNull('deleted_at'),
            ],
            'capacity' => ['required', 'integer', 'min:0', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.min' => 'Class code must be at least 2 characters.',
            'code.max' => 'Class code must not exceed 50 characters.',
            'code.regex' => 'Class code may only contain letters, numbers, hyphens, underscores, slashes, or spaces.',
            'code.unique' => 'This class code is already in use.',
            'name.required' => 'Class name is required.',
            'name.min' => 'Class name must be at least 2 characters.',
            'program_id.required' => 'Program assignment is required.',
            'program_id.exists' => 'Selected program does not exist or is inactive.',
            'academic_year_id.required' => 'Academic year is required.',
            'academic_year_id.exists' => 'Selected academic year is invalid.',
            'semester_id.required' => 'Semester is required.',
            'semester_id.exists' => 'Selected semester is invalid.',
            'intake_id.exists' => 'Selected intake is invalid.',
            'capacity.required' => 'Class capacity is required.',
            'capacity.integer' => 'Class capacity must be a whole number.',
            'capacity.min' => 'Class capacity cannot be negative.',
            'capacity.max' => 'Class capacity cannot exceed 5,000.',
        ];
    }
}
