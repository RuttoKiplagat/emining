<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\TeacherAssignmentStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class TeacherAssignmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = TeacherAssignmentStatus::tryFrom((string) ($this->status ?? 'active'))
            ?? TeacherAssignmentStatus::ACTIVE;

        return [
            'id' => $this->id,
            'teacher_profile_id' => $this->teacher_profile_id,
            'unit_id' => $this->unit_id,
            'class_group_id' => $this->class_group_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'is_terminal' => $statusEnum->isTerminal(),
            'allowed_transitions' => array_map(
                fn (TeacherAssignmentStatus $case) => $case->value,
                $statusEnum->allowedTransitions()
            ),
            'notes' => $this->notes,
            'assigned_by' => $this->assigned_by,
            'updated_by' => $this->updated_by,
            'deactivated_at' => $this->deactivated_at?->toIso8601String(),
            'attendance_sessions_count' => $this->whenCounted('attendanceSessions'),
            'assessments_count' => $this->whenCounted('assessments'),
            'timetable_entries_count' => $this->whenCounted('timetableEntries'),
            'teacher' => $this->whenLoaded('teacherProfile', function () {
                if (! $this->teacherProfile) {
                    return null;
                }

                $t = $this->teacherProfile;

                return [
                    'id' => $t->id,
                    'employee_number' => $t->employee_number,
                    'first_name' => $t->first_name,
                    'last_name' => $t->last_name,
                    'full_name' => trim(($t->first_name ?? '').' '.($t->last_name ?? '')),
                    'phone' => $t->phone,
                    'status' => $t->status instanceof \BackedEnum ? $t->status->value : (string) $t->status,
                    'user' => $t->relationLoaded('user') && $t->user ? [
                        'id' => $t->user->id,
                        'name' => $t->user->name,
                        'email' => $t->user->email,
                        'is_active' => (bool) $t->user->is_active,
                    ] : null,
                    'departments' => $t->relationLoaded('departments')
                        ? $t->departments->map(fn ($d) => ['id' => $d->id, 'code' => $d->code, 'name' => $d->name])->values()->all()
                        : [],
                ];
            }),
            'unit' => $this->whenLoaded('unit', function () {
                if (! $this->unit) {
                    return null;
                }

                return [
                    'id' => $this->unit->id,
                    'code' => $this->unit->code,
                    'name' => $this->unit->name,
                    'credit_hours' => (int) ($this->unit->credit_hours ?? 0),
                    'type' => $this->unit->type ?? 'Core',
                    'is_active' => (bool) ($this->unit->is_active ?? true),
                    'department' => $this->unit->relationLoaded('department') && $this->unit->department ? [
                        'id' => $this->unit->department->id,
                        'code' => $this->unit->department->code,
                        'name' => $this->unit->department->name,
                    ] : null,
                ];
            }),
            'class_group' => $this->whenLoaded('classGroup', function () {
                if (! $this->classGroup) {
                    return null;
                }

                return [
                    'id' => $this->classGroup->id,
                    'code' => $this->classGroup->code,
                    'name' => $this->classGroup->name,
                    'capacity' => (int) ($this->classGroup->capacity ?? 0),
                    'students_count' => (int) ($this->classGroup->active_students_count ?? 0),
                    'is_active' => (bool) ($this->classGroup->is_active ?? true),
                    'program' => $this->classGroup->relationLoaded('program') && $this->classGroup->program ? [
                        'id' => $this->classGroup->program->id,
                        'code' => $this->classGroup->program->code,
                        'name' => $this->classGroup->program->name,
                        'department' => $this->classGroup->program->relationLoaded('department') && $this->classGroup->program->department ? [
                            'id' => $this->classGroup->program->department->id,
                            'code' => $this->classGroup->program->department->code,
                            'name' => $this->classGroup->program->department->name,
                        ] : null,
                    ] : null,
                ];
            }),
            'academic_year' => $this->whenLoaded('academicYear', fn () => $this->academicYear ? [
                'id' => $this->academicYear->id,
                'code' => $this->academicYear->code,
                'name' => $this->academicYear->name,
            ] : null),
            'semester' => $this->whenLoaded('semester', fn () => $this->semester ? [
                'id' => $this->semester->id,
                'academic_year_id' => $this->semester->academic_year_id,
                'code' => $this->semester->code,
                'name' => $this->semester->name,
            ] : null),
            'assigned_by_user' => $this->whenLoaded('assignedBy', fn () => $this->assignedBy ? [
                'id' => $this->assignedBy->id,
                'name' => $this->assignedBy->name,
                'username' => $this->assignedBy->username,
            ] : null),
            'updated_by_user' => $this->whenLoaded('updatedBy', fn () => $this->updatedBy ? [
                'id' => $this->updatedBy->id,
                'name' => $this->updatedBy->name,
                'username' => $this->updatedBy->username,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
