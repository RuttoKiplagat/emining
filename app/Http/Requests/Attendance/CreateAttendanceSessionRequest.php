<?php

declare(strict_types=1);

namespace App\Http\Requests\Attendance;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CreateAttendanceSessionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        foreach (['start_time', 'end_time'] as $field) {
            if ($this->filled($field) && is_string($this->input($field)) && strlen($this->input($field)) === 8) {
                $this->merge([$field => substr($this->input($field), 0, 5)]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'teacher_assignment_id' => ['required', 'integer', Rule::exists('teacher_assignments', 'id')->whereNull('deleted_at')],
            'timetable_entry_id' => ['nullable', 'integer', 'exists:timetable_entries,id'],
            'session_date' => ['required', 'date'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i'],
            'topic' => ['nullable', 'string', 'max:255'],
        ];
    }
}
