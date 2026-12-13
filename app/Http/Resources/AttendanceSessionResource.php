<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttendanceSessionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $summary = null;
        if ($this->relationLoaded('records')) {
            $present = $this->records->where('status', 'present')->count();
            $late = $this->records->where('status', 'late')->count();
            $excused = $this->records->where('status', 'excused')->count();
            $absent = $this->records->where('status', 'absent')->count();
            $total = $present + $late + $excused + $absent;
            $denom = $present + $late + $absent;
            $summary = [
                'total' => $total,
                'present' => $present,
                'late' => $late,
                'excused' => $excused,
                'absent' => $absent,
                'attendance_rate' => $denom > 0 ? round((($present + $late) / $denom) * 100, 1) : ($total > 0 ? 100.0 : 0.0),
            ];
        } elseif (isset($this->records_count)) {
            $present = (int) ($this->present_count ?? 0);
            $late = (int) ($this->late_count ?? 0);
            $excused = (int) ($this->excused_count ?? 0);
            $absent = (int) ($this->absent_count ?? 0);
            $total = (int) $this->records_count;
            $denom = $present + $late + $absent;
            $summary = [
                'total' => $total,
                'present' => $present,
                'late' => $late,
                'excused' => $excused,
                'absent' => $absent,
                'attendance_rate' => $denom > 0 ? round((($present + $late) / $denom) * 100, 1) : ($total > 0 ? 100.0 : 0.0),
            ];
        }

        return [
            'id' => $this->id,
            'teacher_assignment_id' => $this->teacher_assignment_id,
            'timetable_entry_id' => $this->timetable_entry_id,
            'session_date' => $this->session_date->format('Y-m-d'),
            'start_time' => $this->start_time ? substr((string) $this->start_time, 0, 5) : null,
            'end_time' => $this->end_time ? substr((string) $this->end_time, 0, 5) : null,
            'topic' => $this->topic,
            'is_locked' => $this->isLocked(),
            'is_manually_locked' => (bool) $this->is_locked,
            'locked_at' => $this->locked_at?->toIso8601String(),
            'unlocked_at' => $this->unlocked_at?->toIso8601String(),
            'lock_override_reason' => $this->lock_override_reason,
            'summary' => $summary,
            'assignment' => new TeacherAssignmentResource($this->whenLoaded('teacherAssignment')),
            'records' => AttendanceRecordResource::collection($this->whenLoaded('records')),
            'created_at' => $this->created_at,
        ];
    }
}
