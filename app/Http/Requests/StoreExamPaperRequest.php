<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ExamType;
use App\Models\ExamPaper;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreExamPaperRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->can('create', ExamPaper::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reference_number' => ['nullable', 'string', 'max:40'],
            'title' => ['nullable', 'string', 'max:200'],
            'exam_period_id' => ['required', 'integer', 'exists:exam_periods,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'unit_id' => ['required', 'integer', 'exists:units,id'],
            'academic_level' => ['nullable', 'integer', 'min:1', 'max:10'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'exam_type' => ['nullable', 'string', Rule::in(array_column(ExamType::cases(), 'value'))],
            'exam_date' => ['nullable', 'date'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'end_time' => ['nullable', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'min:15', 'max:600'],
            'room_id' => ['nullable', 'integer', 'exists:rooms,id'],
            'venue' => ['nullable', 'string', 'max:150'],
            'invigilator_id' => ['nullable', 'integer', 'exists:teacher_profiles,id'],
            'max_score' => ['required', 'numeric', 'gt:0', 'max:1000'],
            'weight' => ['required', 'numeric', 'min:0', 'max:100'],
            'instructions' => ['nullable', 'string', 'max:3000'],
            'status' => ['nullable', 'string', 'in:draft,scheduled,approved'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $normalize = function (?string $t): ?string {
            if ($t === null || trim($t) === '') {
                return null;
            }
            $t = trim($t);

            return strlen($t) >= 5 && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $t)
                ? substr($t, 0, 5)
                : $t;
        };

        $this->merge([
            'start_time' => $normalize($this->input('start_time')),
            'end_time' => $normalize($this->input('end_time')),
        ]);
    }
}
