<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Unit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Unit::class) ?? false;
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
        if ($this->has('type') && is_string($this->input('type'))) {
            $t = strtolower(trim($this->input('type')));
            if ($t === 'core') {
                $merged['type'] = 'Core';
            } elseif ($t === 'elective') {
                $merged['type'] = 'Elective';
            } else {
                $merged['type'] = trim($this->input('type'));
            }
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
        $activeProgramRule = Rule::exists('programs', 'id')
            ->whereNull('deleted_at')
            ->where('is_active', true);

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
                Rule::unique('units', 'code'),
            ],
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'credit_hours' => ['required', 'integer', 'min:1', 'max:20'],
            'type' => ['required', 'string', Rule::in(['Core', 'Elective'])],
            'is_active' => ['sometimes', 'boolean'],

            // Optional program associations (simple ID list or detailed curriculum offerings)
            'program_ids' => ['sometimes', 'array'],
            'program_ids.*' => ['required', 'integer', 'distinct', $activeProgramRule],

            'program_assignments' => ['sometimes', 'array'],
            'program_assignments.*.program_id' => ['required', 'integer', 'distinct', $activeProgramRule],
            'program_assignments.*.academic_year_level' => ['nullable', 'integer', 'min:1', 'max:6'],
            'program_assignments.*.semester_number' => ['nullable', 'integer', 'min:1', 'max:3'],
            'program_assignments.*.is_core' => ['sometimes', 'boolean'],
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
            'code.required' => 'Unit code is required.',
            'code.min' => 'Unit code must be at least 2 characters.',
            'code.max' => 'Unit code must not exceed 50 characters.',
            'code.regex' => 'Unit code may only contain letters, numbers, hyphens, underscores, or spaces.',
            'code.unique' => 'This unit code is already in use.',
            'name.required' => 'Unit name is required.',
            'name.min' => 'Unit name must be at least 2 characters.',
            'credit_hours.required' => 'Credit hours are required.',
            'credit_hours.integer' => 'Credit hours must be a whole number.',
            'credit_hours.min' => 'Credit hours must be at least 1.',
            'credit_hours.max' => 'Credit hours must not exceed 20.',
            'type.in' => 'Unit type must be either Core or Elective.',
            'program_ids.*.exists' => 'One or more selected programs do not exist or are inactive.',
            'program_assignments.*.program_id.exists' => 'One or more selected programs do not exist or are inactive.',
            'program_assignments.*.program_id.distinct' => 'Duplicate program assignment detected.',
            'program_assignments.*.academic_year_level.min' => 'Year level must be between 1 and 6.',
            'program_assignments.*.academic_year_level.max' => 'Year level must be between 1 and 6.',
            'program_assignments.*.semester_number.min' => 'Semester number must be between 1 and 3.',
            'program_assignments.*.semester_number.max' => 'Semester number must be between 1 and 3.',
        ];
    }
}
