<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceRecordResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'attendance_session_id' => $this->attendance_session_id,
            'student_profile_id' => $this->student_profile_id,
            'status' => $this->status,
            'remarks' => $this->remarks,
            'student' => new StudentResource($this->whenLoaded('student')),
            'session' => new AttendanceSessionResource($this->whenLoaded('session')),
        ];
    }
}
