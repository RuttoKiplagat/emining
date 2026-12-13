<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DepartmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'head_of_department_id' => $this->head_of_department_id,
            'is_active' => (bool) $this->is_active,
            'programs_count' => $this->whenCounted('programs'),
            'units_count' => $this->whenCounted('units'),
            'teachers_count' => $this->whenCounted('teachers'),
            'active_programs_count' => $this->when(
                array_key_exists('active_programs_count', $this->resource->getAttributes()),
                fn () => (int) $this->active_programs_count
            ),
            'students_count' => $this->when(
                array_key_exists('students_count', $this->resource->getAttributes()),
                fn () => (int) $this->students_count
            ),
            'head_of_department' => $this->whenLoaded('headOfDepartment', function () {
                if (! $this->headOfDepartment) {
                    return null;
                }

                return [
                    'id' => $this->headOfDepartment->id,
                    'name' => $this->headOfDepartment->name,
                    'username' => $this->headOfDepartment->username,
                    'email' => $this->headOfDepartment->email,
                ];
            }),
            'programs' => $this->whenLoaded('programs', function () {
                return $this->programs->map(fn ($program) => [
                    'id' => $program->id,
                    'code' => $program->code,
                    'name' => $program->name,
                    'level' => $program->level,
                    'duration_months' => $program->duration_months,
                    'is_active' => (bool) $program->is_active,
                    'students_count' => (int) ($program->student_profiles_count ?? 0),
                    'classes_count' => (int) ($program->class_groups_count ?? 0),
                    'units_count' => (int) ($program->units_count ?? 0),
                    'created_at' => $program->created_at?->toIso8601String(),
                ])->values()->all();
            }),
            'units' => $this->whenLoaded('units', function () {
                return $this->units->map(fn ($unit) => [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                    'credit_hours' => $unit->credit_hours,
                    'type' => $unit->type,
                    'is_active' => (bool) $unit->is_active,
                ])->values()->all();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
