<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UnitRegistrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $itemsLoaded = $this->relationLoaded('items');
        $activeItems = $itemsLoaded ? $this->items->where('status', '!=', 'dropped') : collect();
        $totalCredits = $itemsLoaded
            ? (int) $activeItems->sum(fn ($item) => (int) ($item->unit?->credit_hours ?? 0))
            : 0;

        $statusLabels = [
            'draft' => 'Draft',
            'submitted' => 'Pending Review',
            'approved' => 'Approved',
            'rejected' => 'Rejected',
        ];

        $periodEnrollment = null;
        if ($this->relationLoaded('studentProfile') && $this->studentProfile && $this->studentProfile->relationLoaded('enrollments')) {
            $enrollments = $this->studentProfile->enrollments->where('academic_year_id', $this->academic_year_id);
            $periodEnrollment = $enrollments->first(fn ($e) => ($e->status instanceof \BackedEnum ? $e->status->value : (string) $e->status) === 'active')
                ?? $enrollments->first();
        }

        return [
            'id' => $this->id,
            'student_profile_id' => $this->student_profile_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'status' => $this->status,
            'status_label' => $statusLabels[$this->status] ?? ucfirst((string) $this->status),
            'submitted_at' => $this->submitted_at,
            'approved_at' => $this->approved_at,
            'approved_by' => $this->approved_by,
            'remarks' => $this->remarks,
            'total_credits' => $totalCredits,
            'enrolled_units_count' => $itemsLoaded ? $activeItems->count() : 0,
            'items' => $this->whenLoaded('items', function () {
                return $this->items->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'unit_id' => $item->unit_id,
                        'status' => $item->status,
                        'unit' => $item->unit,
                    ];
                })->values();
            }),
            'enrollment' => $periodEnrollment ? [
                'id' => $periodEnrollment->id,
                'status' => $periodEnrollment->status instanceof \BackedEnum ? $periodEnrollment->status->value : (string) $periodEnrollment->status,
                'program' => $periodEnrollment->relationLoaded('program') && $periodEnrollment->program ? [
                    'id' => $periodEnrollment->program->id,
                    'code' => $periodEnrollment->program->code,
                    'name' => $periodEnrollment->program->name,
                ] : null,
                'class_group' => $periodEnrollment->relationLoaded('classGroup') && $periodEnrollment->classGroup ? [
                    'id' => $periodEnrollment->classGroup->id,
                    'code' => $periodEnrollment->classGroup->code,
                    'name' => $periodEnrollment->classGroup->name,
                ] : null,
            ] : null,
            'student' => $this->whenLoaded('studentProfile', function () use ($periodEnrollment) {
                if (! $this->studentProfile) {
                    return null;
                }

                $st = $this->studentProfile;
                $resolvedProgram = ($periodEnrollment && $periodEnrollment->relationLoaded('program') && $periodEnrollment->program)
                    ? $periodEnrollment->program
                    : ($st->relationLoaded('program') ? $st->program : null);

                return [
                    'id' => $st->id,
                    'admission_number' => $st->admission_number,
                    'first_name' => $st->first_name,
                    'last_name' => $st->last_name,
                    'full_name' => trim(($st->first_name ?? '').' '.($st->last_name ?? '')),
                    'program_id' => $resolvedProgram?->id ?? $st->program_id,
                    'status' => $st->status instanceof \BackedEnum ? $st->status->value : (string) $st->status,
                    'email' => $st->relationLoaded('user') ? $st->user?->email : null,
                    'program' => $resolvedProgram ? [
                        'id' => $resolvedProgram->id,
                        'code' => $resolvedProgram->code,
                        'name' => $resolvedProgram->name,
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
            'approved_by_user' => $this->whenLoaded('approvedBy', fn () => $this->approvedBy ? [
                'id' => $this->approvedBy->id,
                'name' => $this->approvedBy->name,
                'username' => $this->approvedBy->username,
            ] : null),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
