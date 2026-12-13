<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamMarkResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();
        $user = $request->user();
        $canViewSensitivePii = $user && ($user->isSuperAdmin() || $user->hasPermission('students.view_all'));

        $studentPayload = null;
        if ($this->relationLoaded('student') && $this->student) {
            $studentPayload = [
                'id' => $this->student->id,
                'admission_number' => $this->student->admission_number,
                'first_name' => $this->student->first_name,
                'last_name' => $this->student->last_name,
                'other_names' => $this->student->other_names,
                'full_name' => trim(implode(' ', array_filter([$this->student->first_name, $this->student->other_names, $this->student->last_name]))),
                'status' => $this->student->status instanceof \BackedEnum ? $this->student->status->value : $this->student->status,
                'user' => $this->student->relationLoaded('user') && $this->student->user ? [
                    'id' => $this->student->user->id,
                    'name' => $this->student->user->name,
                    'email' => $canViewSensitivePii ? $this->student->user->email : null,
                ] : null,
            ];
            if ($canViewSensitivePii) {
                $studentPayload['phone'] = $this->student->phone;
                $studentPayload['national_id'] = $this->student->national_id;
            }
        }

        $maxScore = $this->max_score !== null
            ? (float) $this->max_score
            : ($this->relationLoaded('examPaper') && $this->examPaper ? (float) $this->examPaper->max_score : null);

        $percentage = (! $this->is_absent && $this->score !== null && $maxScore && $maxScore > 0)
            ? round(((float) $this->score / $maxScore) * 100, 2)
            : null;

        return [
            'id' => $this->id,
            'exam_paper_id' => $this->exam_paper_id,
            'student_profile_id' => $this->student_profile_id,
            'score' => $this->score !== null ? (string) $this->score : null,
            'max_score' => $maxScore !== null ? number_format($maxScore, 2, '.', '') : null,
            'percentage' => $percentage,
            'is_absent' => (bool) $this->is_absent,
            'irregularity_reported' => (bool) $this->irregularity_reported,
            'entry_status' => $statusEnum->value,
            'entry_status_label' => $statusEnum->label(),
            'remarks' => $this->remarks,
            'override_reason' => $this->override_reason,
            'entered_by' => $this->relationLoaded('enteredBy') && $this->enteredBy ? [
                'id' => $this->enteredBy->id,
                'name' => $this->enteredBy->name,
                'username' => $this->enteredBy->username,
            ] : null,
            'updated_by' => $this->relationLoaded('updatedBy') && $this->updatedBy ? [
                'id' => $this->updatedBy->id,
                'name' => $this->updatedBy->name,
                'username' => $this->updatedBy->username,
            ] : null,
            'submitted_by' => $this->relationLoaded('submittedBy') && $this->submittedBy ? [
                'id' => $this->submittedBy->id,
                'name' => $this->submittedBy->name,
                'username' => $this->submittedBy->username,
            ] : null,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'locked_by' => $this->relationLoaded('lockedBy') && $this->lockedBy ? [
                'id' => $this->lockedBy->id,
                'name' => $this->lockedBy->name,
                'username' => $this->lockedBy->username,
            ] : null,
            'locked_at' => $this->locked_at?->toIso8601String(),
            'student' => $studentPayload,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
