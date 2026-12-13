<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\EnrollmentStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentEnrollmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->status instanceof EnrollmentStatus
            ? $this->status
            : (EnrollmentStatus::tryFrom((string) $this->status) ?? EnrollmentStatus::ACTIVE);

        return [
            'id' => $this->id,
            'student_profile_id' => $this->student_profile_id,
            'program_id' => $this->program_id,
            'class_group_id' => $this->class_group_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'intake_id' => $this->intake_id,
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'is_terminal' => $statusEnum->isTerminal(),
            'allowed_transitions' => array_map(
                fn (EnrollmentStatus $next) => [
                    'value' => $next->value,
                    'label' => $next->label(),
                ],
                $statusEnum->allowedTransitions()
            ),
            'enrollment_date' => $this->enrollment_date?->format('Y-m-d'),
            'remarks' => $this->remarks,
            'student' => $this->whenLoaded('studentProfile', function () {
                if (! $this->studentProfile) {
                    return null;
                }

                $st = $this->studentProfile;

                return [
                    'id' => $st->id,
                    'admission_number' => $st->admission_number,
                    'first_name' => $st->first_name,
                    'last_name' => $st->last_name,
                    'full_name' => trim(($st->first_name ?? '').' '.($st->last_name ?? '')),
                    'email' => $st->relationLoaded('user') ? $st->user?->email : null,
                    'phone' => $st->phone,
                    'status' => $st->status instanceof \BackedEnum ? $st->status->value : (string) $st->status,
                ];
            }),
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
                    'academic_year_id' => $this->semester->academic_year_id,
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
            'enrolled_by_user' => $this->whenLoaded('enrolledBy', fn () => $this->enrolledBy ? [
                'id' => $this->enrolledBy->id,
                'name' => $this->enrolledBy->name,
                'username' => $this->enrolledBy->username,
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
