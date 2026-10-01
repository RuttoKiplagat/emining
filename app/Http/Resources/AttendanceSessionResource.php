<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'teacher_assignment_id' => $this->teacher_assignment_id,
            'session_date' => $this->session_date->format('Y-m-d'),
            'start_time' => $this->start_time,
            'end_time' => $this->end_time,
            'topic' => $this->topic,
            'is_locked' => $this->isLocked(),
            'assignment' => new TeacherAssignmentResource($this->whenLoaded('teacherAssignment')),
            'records' => AttendanceRecordResource::collection($this->whenLoaded('records')),
            'created_at' => $this->created_at,
        ];
    }
}