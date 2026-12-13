<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ClassGroupResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $activeCount = null;
        if (array_key_exists('active_students_count', $this->resource->getAttributes())) {
            $activeCount = (int) $this->active_students_count;
        } elseif ($this->relationLoaded('activeStudents')) {
            $activeCount = $this->activeStudents->count();
        } elseif ($this->relationLoaded('students')) {
            $activeCount = $this->students->filter(fn ($s) => ($s->pivot?->status ?? 'active') === 'active')->count();
        } elseif (array_key_exists('students_count', $this->resource->getAttributes())) {
            $activeCount = (int) $this->students_count;
        }

        $capacity = (int) $this->capacity;
        $remainingCapacity = ($capacity > 0 && $activeCount !== null)
            ? max(0, $capacity - $activeCount)
            : null;

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'program_id' => $this->program_id,
            'intake_id' => $this->intake_id,
            'capacity' => $capacity,
            'is_active' => (bool) ($this->is_active ?? true),
            'students_count' => $activeCount ?? 0,
            'members_count' => $activeCount ?? 0,
            'remaining_capacity' => $remainingCapacity,
            'total_students_history_count' => $this->whenCounted('students'),
            'teacher_assignments_count' => $this->whenCounted('teacherAssignments'),
            'program' => $this->whenLoaded('program', function () {
                if (! $this->program) {
                    return null;
                }

                return [
                    'id' => $this->program->id,
                    'code' => $this->program->code,
                    'name' => $this->program->name,
                    'level' => $this->program->level,
                    'is_active' => (bool) $this->program->is_active,
                    'department' => $this->program->relationLoaded('department') && $this->program->department ? [
                        'id' => $this->program->department->id,
                        'code' => $this->program->department->code,
                        'name' => $this->program->department->name,
                    ] : null,
                ];
            }),
            'academic_year' => $this->whenLoaded('academicYear', function () {
                if (! $this->academicYear) {
                    return null;
                }

                return [
                    'id' => $this->academicYear->id,
                    'code' => $this->academicYear->code,
                    'name' => $this->academicYear->name,
                    'is_current' => (bool) $this->academicYear->is_current,
                    'is_active' => (bool) $this->academicYear->is_active,
                ];
            }),
            'semester' => $this->whenLoaded('semester', function () {
                if (! $this->semester) {
                    return null;
                }

                return [
                    'id' => $this->semester->id,
                    'code' => $this->semester->code,
                    'name' => $this->semester->name,
                    'is_current' => (bool) $this->semester->is_current,
                    'is_active' => (bool) $this->semester->is_active,
                ];
            }),
            'intake' => $this->whenLoaded('intake', function () {
                if (! $this->intake) {
                    return null;
                }

                return [
                    'id' => $this->intake->id,
                    'name' => $this->intake->name,
                    'is_active' => (bool) $this->intake->is_active,
                ];
            }),
            'students' => $this->when(
                $this->relationLoaded('activeStudents') || $this->relationLoaded('students'),
                function () {
                    $roster = $this->relationLoaded('activeStudents')
                        ? $this->activeStudents
                        : $this->students->filter(fn ($s) => ($s->pivot?->status ?? 'active') === 'active');

                    return $roster->map(fn ($s) => [
                        'id' => $s->id,
                        'admission_number' => $s->admission_number,
                        'first_name' => $s->first_name,
                        'last_name' => $s->last_name,
                        'full_name' => trim(($s->first_name ?? '').' '.($s->last_name ?? '')),
                        'program_id' => $s->program_id,
                        'status' => $s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status,
                        'enrollment_status' => $s->pivot?->status ?? 'active',
                        'enrolled_at' => $s->pivot?->created_at?->toIso8601String(),
                    ])->values()->all();
                }
            ),
            'historical_students' => $this->whenLoaded('historicalStudents', function () {
                return $this->historicalStudents->map(fn ($s) => [
                    'id' => $s->id,
                    'admission_number' => $s->admission_number,
                    'first_name' => $s->first_name,
                    'last_name' => $s->last_name,
                    'full_name' => trim(($s->first_name ?? '').' '.($s->last_name ?? '')),
                    'program_id' => $s->program_id,
                    'status' => $s->status instanceof \BackedEnum ? $s->status->value : (string) $s->status,
                    'enrollment_status' => $s->pivot?->status ?? 'dropped',
                    'enrolled_at' => $s->pivot?->created_at?->toIso8601String(),
                    'updated_at' => $s->pivot?->updated_at?->toIso8601String(),
                ])->values()->all();
            }),
            'teacher_assignments' => $this->whenLoaded('teacherAssignments', function () {
                return $this->teacherAssignments->map(fn ($ta) => [
                    'id' => $ta->id,
                    'teacher_name' => $ta->teacherProfile
                        ? trim(($ta->teacherProfile->first_name ?? '').' '.($ta->teacherProfile->last_name ?? ''))
                        : 'Unassigned',
                    'employee_number' => $ta->teacherProfile?->employee_number,
                    'unit_id' => $ta->unit_id,
                    'unit_code' => $ta->unit?->code,
                    'unit_name' => $ta->unit?->name,
                    'status' => $ta->status ?? 'active',
                    'academic_year_name' => $ta->relationLoaded('academicYear') ? $ta->academicYear?->name : null,
                    'semester_name' => $ta->relationLoaded('semester') ? $ta->semester?->name : null,
                ])->values()->all();
            }),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
