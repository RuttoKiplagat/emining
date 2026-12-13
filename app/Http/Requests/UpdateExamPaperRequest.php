<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ExamType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateExamPaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        $paper = $this->route('examPaper');

        return $paper && (bool) $this->user()?->can('update', $paper);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reference_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'title' => ['sometimes', 'nullable', 'string', 'max:200'],
            'exam_period_id' => ['sometimes', 'required', 'integer', 'exists:exam_periods,id'],
            'program_id' => ['sometimes', 'nullable', 'integer', 'exists:programs,id'],
            'unit_id' => ['sometimes', 'required', 'integer', 'exists:units,id'],
            'academic_level' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'class_group_id' => ['sometimes', 'nullable', 'integer', 'exists:classes,id'],
            'exam_type' => ['sometimes', 'required', 'string', Rule::in(array_column(ExamType::cases(), 'value'))],
            'exam_date' => ['sometimes', 'nullable', 'date'],
            'start_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'end_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'duration_minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:600'],
            'room_id' => ['sometimes', 'nullable', 'integer', 'exists:rooms,id'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:150'],
            'invigilator_id' => ['sometimes', 'nullable', 'integer', 'exists:teacher_profiles,id'],
            'max_score' => ['sometimes', 'required', 'numeric', 'gt:0', 'max:1000'],
            'weight' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'status' => ['sometimes', 'string', 'in:draft,scheduled,approved,in_progress,completed,cancelled,marks_entry,submitted,locked'],
            'cancellation_reason' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $updates = [];
        foreach (['start_time', 'end_time'] as $field) {
            if ($this->has($field)) {
                $val = $this->input($field);
                if ($val === null || trim((string) $val) === '') {
                    $updates[$field] = null;
                } else {
                    $t = trim((string) $val);
                    $updates[$field] = strlen($t) >= 5 && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)
                        ? substr($t, 0, 5)
                        : $t;
                }
            }
        }
        if ($updates !== []) {
            $this->merge($updates);
        }
    }
}
