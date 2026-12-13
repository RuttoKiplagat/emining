<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProgramResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $departmentLoaded = $this->relationLoaded('department') && $this->department !== null;
        $departmentHasUnitsCount = $departmentLoaded
            && array_key_exists('units_count', $this->department->getAttributes());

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
            'classes_count' => $this->whenCounted('classGroups'),
            'units_count' => $this->whenCounted('units'),
            'fee_structures_count' => $this->whenCounted('feeStructures'),
            'admission_applications_count' => $this->whenCounted('admissionApplications'),
            'department_units_count' => $this->when(
                $departmentHasUnitsCount,
                fn () => (int) $this->department->units_count
            ),
            'units' => $this->whenLoaded('units', function () {
                return $this->units->map(fn ($unit) => [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                    'credit_hours' => (int) $unit->credit_hours,
                    'type' => $unit->type,
                    'is_active' => (bool) $unit->is_active,
                    'department' => $unit->relationLoaded('department') && $unit->department ? [
                        'id' => $unit->department->id,
                        'code' => $unit->department->code,
                        'name' => $unit->department->name,
                    ] : null,
                    'academic_year_level' => $unit->pivot?->academic_year_level !== null
                        ? (int) $unit->pivot->academic_year_level
                        : null,
                    'semester_number' => $unit->pivot?->semester_number !== null
                        ? (int) $unit->pivot->semester_number
                        : null,
                    'is_core' => $unit->pivot?->is_core !== null
                        ? (bool) $unit->pivot->is_core
                        : true,
                ])->values()->all();
            }),
            'department_units' => $this->when(
                $departmentLoaded && $this->department->relationLoaded('units'),
                fn () => $this->department->units->map(fn ($unit) => [
                    'id' => $unit->id,
                    'code' => $unit->code,
                    'name' => $unit->name,
                    'credit_hours' => (int) $unit->credit_hours,
                    'type' => $unit->type,
                    'is_active' => (bool) $unit->is_active,
                ])->values()->all()
            ),
            'classes' => $this->whenLoaded('classGroups', function () {
                return $this->classGroups->map(function ($cls) {
                    $activeCount = (int) ($cls->active_students_count ?? 0);
                    $capacity = (int) $cls->capacity;

                    return [
                        'id' => $cls->id,
                        'code' => $cls->code,
                        'name' => $cls->name,
                        'capacity' => $capacity,
                        'students_count' => $activeCount,
                        'remaining_capacity' => $capacity > 0 ? max(0, $capacity - $activeCount) : null,
                        'is_active' => (bool) ($cls->is_active ?? true),
                        'academic_year_name' => $cls->academicYear?->name ?? $cls->academicYear?->code,
                        'semester_name' => $cls->semester?->name ?? $cls->semester?->code,
                    ];
                })->values()->all();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
