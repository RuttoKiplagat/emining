<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\TimetableStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTimetableEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) ($this->user()?->isSuperAdmin() || $this->user()?->hasPermission('timetable.manage'));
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
            'teacher_assignment_id' => ['sometimes', 'required', 'integer', Rule::exists('teacher_assignments', 'id')->whereNull('deleted_at')],
            'room_id' => ['sometimes', 'required', 'integer', Rule::exists('rooms', 'id')->whereNull('deleted_at')],
            'day_of_week' => ['sometimes', 'required', 'integer', 'between:1,7'],
            'start_time' => ['sometimes', 'required', 'date_format:H:i'],
            'end_time' => ['sometimes', 'required', 'date_format:H:i'],
            'type' => ['sometimes', 'required', 'string', 'max:100'],
            'status' => ['sometimes', 'string', Rule::in(TimetableStatus::values())],
            'notes' => ['nullable', 'string', 'max:500'],
        ];
    }
}
