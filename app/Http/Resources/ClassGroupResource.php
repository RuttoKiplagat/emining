<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClassGroupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'program_id' => $this->program_id,
            'intake_id' => $this->intake_id,
            'capacity' => $this->capacity,
            'members_count' => $this->whenLoaded('students', function() { return $this->students->count(); }),
            'students' => $this->whenLoaded('students'), // You might want to map this with StudentProfileResource
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}