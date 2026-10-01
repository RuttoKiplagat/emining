<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeacherAssignmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'teacher_profile_id' => $this->teacher_profile_id,
            'unit_id' => $this->unit_id,
            'class_group_id' => $this->class_group_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'teacher' => $this->whenLoaded('teacherProfile'),
            'unit' => $this->whenLoaded('unit'),
            'class_group' => $this->whenLoaded('classGroup'),
            'created_at' => $this->created_at,
        ];
    }
}