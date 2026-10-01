<?php
namespace App\Http\Requests\Attendance;
use Illuminate\Foundation\Http\FormRequest;

class CreateAttendanceSessionRequest extends FormRequest
{
    public function authorize() { return true; }
    public function rules()
    {
        return [
            'teacher_assignment_id' => 'required|exists:teacher_assignments,id',
            'session_date' => 'required|date',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            'topic' => 'nullable|string|max:255',
        ];
    }
}