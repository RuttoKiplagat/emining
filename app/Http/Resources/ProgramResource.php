<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProgramResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'department_id' => $this->department_id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'duration_months' => (int) $this->duration_months,
            'level' => $this->level,
            'is_active' => (bool) $this->is_active,
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'students_count' => $this->whenCounted('studentProfiles'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}