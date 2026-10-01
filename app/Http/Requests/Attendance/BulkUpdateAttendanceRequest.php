<?php
namespace App\Http\Requests\Attendance;
use Illuminate\Foundation\Http\FormRequest;

class BulkUpdateAttendanceRequest extends FormRequest
{
    public function authorize() { return true; }
    public function rules()
    {
        return [
            'records' => 'required|array',
            'records.*.student_profile_id' => 'required|exists:student_profiles,id',
            'records.*.status' => 'required|in:present,absent,late,excused',
            'records.*.remarks' => 'nullable|string|max:255',
        ];
    }
}