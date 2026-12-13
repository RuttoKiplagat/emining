<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Services\ExaminationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamPaperResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();
        $typeEnum = $this->typeEnum();
        $marksSummary = $this->getAttribute('computed_marks_summary');
        if ($marksSummary === null && $this->relationLoaded('marks')) {
            $marksSummary = app(ExaminationService::class)->buildMarksSummary($this->resource);
        }

        return [
            'id' => $this->id,
            'reference_number' => $this->reference_number,
            'title' => $this->title,
            'exam_period_id' => $this->exam_period_id,
            'program_id' => $this->program_id,
            'unit_id' => $this->unit_id,
            'academic_level' => $this->academic_level,
            'class_group_id' => $this->class_group_id,
            'exam_type' => $typeEnum->value,
            'exam_type_label' => $typeEnum->label(),
            'exam_date' => $this->exam_date?->format('Y-m-d'),
            'start_time' => $this->start_time ? substr((string) $this->start_time, 0, 5) : null,
            'end_time' => $this->end_time ? substr((string) $this->end_time, 0, 5) : null,
            'duration_minutes' => $this->duration_minutes !== null ? (int) $this->duration_minutes : null,
            'room_id' => $this->room_id,
            'venue' => $this->venue ?? ($this->relationLoaded('room') && $this->room ? $this->room->name : null),
            'invigilator_id' => $this->invigilator_id,
            'max_score' => $this->max_score !== null ? (string) $this->max_score : null,
            'weight' => $this->weight !== null ? (string) $this->weight : null,
            'instructions' => $this->instructions,
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'is_terminal' => $statusEnum->isTerminalForScheduling(),
            'is_schedule_locked' => $statusEnum->isScheduleLocked(),
            'is_open_for_marks' => $statusEnum->isOpenForMarksEntry(),
            'is_marks_locked' => $statusEnum->isMarksLocked(),
            'is_marks_submitted' => $statusEnum->isMarksSubmittedOrLocked(),
            'allowed_transitions' => array_map(fn ($s) => $s->value, $statusEnum->allowedTransitions()),
            'marks_summary' => $marksSummary,
            'cancellation_reason' => $this->cancellation_reason,
            'scheduled_at' => $this->scheduled_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'started_at' => $this->started_at?->toIso8601String(),
            'completed_at' => $this->completed_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'exam_period' => $this->whenLoaded('examPeriod', fn () => $this->examPeriod ? [
                'id' => $this->examPeriod->id,
                'code' => $this->examPeriod->code,
                'name' => $this->examPeriod->name,
                'academic_year_id' => $this->examPeriod->academic_year_id,
                'semester_id' => $this->examPeriod->semester_id,
                'start_date' => $this->examPeriod->start_date?->format('Y-m-d'),
                'end_date' => $this->examPeriod->end_date?->format('Y-m-d'),
                'status' => $this->examPeriod->status,
                'academic_year' => $this->examPeriod->relationLoaded('academicYear') && $this->examPeriod->academicYear ? [
                    'id' => $this->examPeriod->academicYear->id,
                    'code' => $this->examPeriod->academicYear->code,
                    'name' => $this->examPeriod->academicYear->name,
                ] : null,
                'semester' => $this->examPeriod->relationLoaded('semester') && $this->examPeriod->semester ? [
                    'id' => $this->examPeriod->semester->id,
                    'code' => $this->examPeriod->semester->code,
                    'name' => $this->examPeriod->semester->name,
                ] : null,
            ] : null),
            'program' => $this->whenLoaded('program', fn () => $this->program ? [
                'id' => $this->program->id,
                'code' => $this->program->code,
                'name' => $this->program->name,
                'level' => $this->program->level,
            ] : null),
            'unit' => $this->whenLoaded('unit', fn () => $this->unit ? [
                'id' => $this->unit->id,
                'code' => $this->unit->code,
                'name' => $this->unit->name,
                'credit_hours' => $this->unit->credit_hours,
                'is_active' => (bool) $this->unit->is_active,
            ] : null),
            'class_group' => $this->whenLoaded('classGroup', fn () => $this->classGroup ? [
                'id' => $this->classGroup->id,
                'code' => $this->classGroup->code,
                'name' => $this->classGroup->name,
                'capacity' => $this->classGroup->capacity,
                'is_active' => (bool) $this->classGroup->is_active,
            ] : null),
            'room' => $this->whenLoaded('room', fn () => $this->room ? [
                'id' => $this->room->id,
                'name' => $this->room->name,
                'capacity' => $this->room->capacity,
                'type' => $this->room->type,
                'is_active' => (bool) $this->room->is_active,
            ] : null),
            'invigilator' => $this->whenLoaded('invigilator', fn () => $this->invigilator ? [
                'id' => $this->invigilator->id,
                'employee_number' => $this->invigilator->employee_number,
                'first_name' => $this->invigilator->first_name,
                'last_name' => $this->invigilator->last_name,
                'full_name' => trim(($this->invigilator->first_name ?? '').' '.($this->invigilator->last_name ?? '')),
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'username' => $this->creator->username,
            ] : null),
            'updater' => $this->whenLoaded('updater', fn () => $this->updater ? [
                'id' => $this->updater->id,
                'name' => $this->updater->name,
                'username' => $this->updater->username,
            ] : null),
            'scheduler' => $this->whenLoaded('scheduler', fn () => $this->scheduler ? [
                'id' => $this->scheduler->id,
                'name' => $this->scheduler->name,
                'username' => $this->scheduler->username,
            ] : null),
            'approver' => $this->whenLoaded('approver', fn () => $this->approver ? [
                'id' => $this->approver->id,
                'name' => $this->approver->name,
                'username' => $this->approver->username,
            ] : null),
            'canceller' => $this->whenLoaded('canceller', fn () => $this->canceller ? [
                'id' => $this->canceller->id,
                'name' => $this->canceller->name,
                'username' => $this->canceller->username,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
