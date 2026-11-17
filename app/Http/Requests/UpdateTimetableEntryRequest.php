<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateTimetableEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('timetable.manage');
    }

    public function rules(): array
    {
        return [
            'teacher_assignment_id' => 'sometimes|required|exists:teacher_assignments,id',
            'room_id' => 'sometimes|required|exists:rooms,id',
            'day_of_week' => 'sometimes|required|integer|between:1,7',
            'start_time' => 'sometimes|required|date_format:H:i',
            'end_time' => 'sometimes|required|date_format:H:i|after:start_time',
            'type' => 'sometimes|required|string|max:100'
        ];
    }
}
