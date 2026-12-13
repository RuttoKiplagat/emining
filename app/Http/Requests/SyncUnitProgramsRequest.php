<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class SyncUnitProgramsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $unit = $this->route('unit');

        return $unit ? ($this->user()?->can('update', $unit) ?? false) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $unit = $this->route('unit');
        $existingProgramIds = is_object($unit)
            ? $unit->programs()->pluck('programs.id')->map(fn ($pid) => (int) $pid)->all()
            : [];

        $incomingIds = collect($this->input('program_ids', []))
            ->merge(collect($this->input('program_assignments', []))->pluck('program_id'))
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values()
            ->all();

        $programsById = empty($incomingIds)
            ? collect()
            : Program::whereNull('deleted_at')->whereIn('id', $incomingIds)->get()->keyBy('id');

        $programIntegrityClosure = function (string $attribute, mixed $value, \Closure $fail) use ($existingProgramIds, $programsById): void {
            if (! is_numeric($value)) {
                $fail('Selected program is invalid.');

                return;
            }
            $programId = (int) $value;
            $program = $programsById->get($programId);
            if (! $program) {
                $fail('Selected program does not exist.');

                return;
            }
            if (! $program->is_active && ! in_array($programId, $existingProgramIds, true)) {
                $fail('Cannot assign unit to an inactive program.');
            }
        };

        return [
            'program_ids' => ['sometimes', 'array'],
            'program_ids.*' => ['required', 'integer', 'distinct', $programIntegrityClosure],

            'program_assignments' => ['sometimes', 'array'],
            'program_assignments.*.program_id' => ['required', 'integer', 'distinct', $programIntegrityClosure],
            'program_assignments.*.academic_year_level' => ['nullable', 'integer', 'min:1', 'max:6'],
            'program_assignments.*.semester_number' => ['nullable', 'integer', 'min:1', 'max:3'],
            'program_assignments.*.is_core' => ['sometimes', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if (! $this->has('program_ids') && ! $this->has('program_assignments')) {
                    $validator->errors()->add(
                        'program_assignments',
                        'Provide either program_ids or program_assignments.'
                    );
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'program_assignments.*.program_id.distinct' => 'Duplicate program assignment detected.',
            'program_assignments.*.academic_year_level.min' => 'Academic year level must be between 1 and 6.',
            'program_assignments.*.academic_year_level.max' => 'Academic year level must be between 1 and 6.',
            'program_assignments.*.semester_number.min' => 'Semester number must be between 1 and 3.',
            'program_assignments.*.semester_number.max' => 'Semester number must be between 1 and 3.',
        ];
    }
}
