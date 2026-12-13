<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UnitResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'department_id' => $this->department_id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'credit_hours' => (int) $this->credit_hours,
            'type' => $this->type,
            'is_active' => (bool) $this->is_active,
            'department' => new DepartmentResource($this->whenLoaded('department')),
            'programs_count' => $this->whenCounted('programs'),
            'prerequisites_count' => $this->whenCounted('prerequisites'),
            'dependent_units_count' => $this->whenCounted('dependentUnits'),
            'teacher_assignments_count' => $this->whenCounted('teacherAssignments'),
            'registrations_count' => $this->whenCounted('registrationItems'),
            'exam_papers_count' => $this->whenCounted('examPapers'),
            'results_count' => $this->whenCounted('studentUnitResults'),
            'supplementary_exams_count' => $this->whenCounted('supplementarySpecialExams'),
            'programs' => $this->whenLoaded('programs', function () {
                return $this->programs->map(fn ($program) => [
                    'id' => $program->id,
                    'department_id' => $program->department_id,
                    'code' => $program->code,
                    'name' => $program->name,
                    'level' => $program->level,
                    'is_active' => (bool) $program->is_active,
                    'department' => $program->relationLoaded('department') && $program->department ? [
                        'id' => $program->department->id,
                        'code' => $program->department->code,
                        'name' => $program->department->name,
                    ] : null,
                    'academic_year_level' => $program->pivot?->academic_year_level !== null
                        ? (int) $program->pivot->academic_year_level
                        : null,
                    'semester_number' => $program->pivot?->semester_number !== null
                        ? (int) $program->pivot->semester_number
                        : null,
                    'is_core' => $program->pivot?->is_core !== null
                        ? (bool) $program->pivot->is_core
                        : true,
                ])->values()->all();
            }),
            'prerequisites' => $this->whenLoaded('prerequisites', function () {
                return $this->prerequisites->map(fn ($pre) => [
                    'id' => $pre->id,
                    'code' => $pre->code,
                    'name' => $pre->name,
                    'credit_hours' => (int) $pre->credit_hours,
                    'type' => $pre->type,
                    'is_active' => (bool) $pre->is_active,
                ])->values()->all();
            }),
            'dependent_units' => $this->whenLoaded('dependentUnits', function () {
                return $this->dependentUnits->map(fn ($dep) => [
                    'id' => $dep->id,
                    'code' => $dep->code,
                    'name' => $dep->name,
                    'credit_hours' => (int) $dep->credit_hours,
                    'type' => $dep->type,
                    'is_active' => (bool) $dep->is_active,
                ])->values()->all();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
