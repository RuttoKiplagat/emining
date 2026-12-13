<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\AdmissionApplication;
use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/** @mixin AdmissionApplication */
class AdmissionApplicationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();
        $activeDocs = $this->relationLoaded('documents')
            ? $this->documents->whereNull('replaced_by_document_id')->values()
            : collect();

        $completeness = $this->computeCompleteness($activeDocs);

        return [
            'id' => $this->id,
            'reference_number' => $this->reference_number,
            'first_name' => $this->first_name,
            'middle_name' => $this->middle_name,
            'last_name' => $this->last_name,
            'full_name' => trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name]))),
            'email' => $this->email,
            'phone' => $this->phone,
            'alternative_phone' => $this->alternative_phone,
            'dob' => $this->dob?->format('Y-m-d'),
            'gender' => $this->gender,
            'national_id' => $this->national_id,
            'address' => $this->address,
            'previous_institution' => $this->previous_institution,
            'highest_qualification' => $this->highest_qualification,
            'qualification_year' => $this->qualification_year,
            'qualification_grade' => $this->qualification_grade,
            'guardian_name' => $this->guardian_name,
            'guardian_relationship' => $this->guardian_relationship,
            'guardian_phone' => $this->guardian_phone,
            'guardian_email' => $this->guardian_email,
            'program_id' => $this->program_id,
            'intake_id' => $this->intake_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'class_group_id' => $this->class_group_id,
            'status' => $this->status,
            'status_label' => $statusEnum->label(),
            'is_terminal' => $statusEnum->isTerminal(),
            'is_editable' => $statusEnum->isEditableByStaff(),
            'allowed_transitions' => array_map(
                fn ($s) => ['value' => $s->value, 'label' => $s->label()],
                $statusEnum->allowedTransitions()
            ),
            'application_date' => $this->application_date?->toIso8601String(),
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_by' => $this->reviewed_by,
            'review_date' => $this->review_date?->toIso8601String(),
            'decided_by' => $this->decided_by,
            'decided_at' => $this->decided_at?->toIso8601String(),
            'accepted_by' => $this->accepted_by,
            'accepted_at' => $this->accepted_at?->toIso8601String(),
            'enrolled_by' => $this->enrolled_by,
            'enrolled_at' => $this->enrolled_at?->toIso8601String(),
            'remarks' => $this->remarks,
            'review_notes' => $this->review_notes,
            'rejection_reason' => $this->rejection_reason,
            'missing_documents_notes' => $this->missing_documents_notes,
            'conversion_notes' => $this->conversion_notes,
            'created_student_id' => $this->created_student_id,
            'created_enrollment_id' => $this->created_enrollment_id,
            'can_convert' => $this->status === 'accepted' && $this->created_student_id === null,
            'completeness' => $completeness,
            'program' => $this->whenLoaded('program', fn () => $this->program ? [
                'id' => $this->program->id,
                'code' => $this->program->code,
                'name' => $this->program->name,
                'level' => $this->program->level ?? null,
                'is_active' => (bool) $this->program->is_active,
            ] : null),
            'intake' => $this->whenLoaded('intake', fn () => $this->intake ? [
                'id' => $this->intake->id,
                'name' => $this->intake->name,
                'academic_year_id' => $this->intake->academic_year_id,
                'start_date' => $this->intake->start_date?->format('Y-m-d'),
                'end_date' => $this->intake->end_date?->format('Y-m-d'),
                'is_active' => (bool) $this->intake->is_active,
            ] : null),
            'academic_year' => $this->whenLoaded('academicYear', fn () => $this->academicYear ? [
                'id' => $this->academicYear->id,
                'code' => $this->academicYear->code,
                'name' => $this->academicYear->name,
                'is_active' => (bool) $this->academicYear->is_active,
            ] : null),
            'semester' => $this->whenLoaded('semester', fn () => $this->semester ? [
                'id' => $this->semester->id,
                'code' => $this->semester->code,
                'name' => $this->semester->name,
                'is_active' => (bool) $this->semester->is_active,
            ] : null),
            'class_group' => $this->whenLoaded('classGroup', fn () => $this->classGroup ? [
                'id' => $this->classGroup->id,
                'code' => $this->classGroup->code,
                'name' => $this->classGroup->name,
            ] : null),
            'reviewer' => $this->whenLoaded('reviewer', fn () => $this->reviewer ? [
                'id' => $this->reviewer->id,
                'name' => $this->reviewer->name,
                'username' => $this->reviewer->username,
            ] : null),
            'decided_by_user' => $this->whenLoaded('decidedBy', fn () => $this->decidedBy ? [
                'id' => $this->decidedBy->id,
                'name' => $this->decidedBy->name,
                'username' => $this->decidedBy->username,
            ] : null),
            'accepted_by_user' => $this->whenLoaded('acceptedBy', fn () => $this->acceptedBy ? [
                'id' => $this->acceptedBy->id,
                'name' => $this->acceptedBy->name,
                'username' => $this->acceptedBy->username,
            ] : null),
            'enrolled_by_user' => $this->whenLoaded('enrolledBy', fn () => $this->enrolledBy ? [
                'id' => $this->enrolledBy->id,
                'name' => $this->enrolledBy->name,
                'username' => $this->enrolledBy->username,
            ] : null),
            'student' => $this->whenLoaded('student', fn () => $this->student ? [
                'id' => $this->student->id,
                'admission_number' => $this->student->admission_number,
                'first_name' => $this->student->first_name,
                'last_name' => $this->student->last_name,
                'status' => $this->student->status instanceof \BackedEnum ? $this->student->status->value : (string) $this->student->status,
            ] : null),
            'enrollment' => $this->whenLoaded('enrollment', fn () => $this->enrollment ? [
                'id' => $this->enrollment->id,
                'status' => $this->enrollment->status instanceof \BackedEnum ? $this->enrollment->status->value : (string) $this->enrollment->status,
                'enrollment_date' => $this->enrollment->enrollment_date?->format('Y-m-d'),
            ] : null),
            'documents' => $this->whenLoaded('documents', fn () => DocumentResource::collection($this->documents)->resolve()),
            'status_histories' => $this->whenLoaded('statusHistories', fn () => $this->statusHistories->map(fn ($h) => [
                'id' => $h->id,
                'from_status' => $h->from_status,
                'to_status' => $h->to_status,
                'action' => $h->action,
                'reason' => $h->reason,
                'notes' => $h->notes,
                'changed_by' => $h->changedBy ? $h->changedBy->name : 'Public / System',
                'metadata' => $h->metadata,
                'created_at' => $h->created_at?->toIso8601String(),
            ])->values()->all()),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Collection<int, Document>  $activeDocs
     * @return array<string, mixed>
     */
    private function computeCompleteness($activeDocs): array
    {
        $requiredTypes = collect(Document::DOCUMENT_TYPES)
            ->filter(fn ($cfg) => $cfg['required_for_admission'])
            ->keys()
            ->values()
            ->all();

        $profileComplete = ! empty($this->first_name)
            && ! empty($this->last_name)
            && ! empty($this->phone)
            && ! empty($this->dob)
            && ! empty($this->gender)
            && ! empty($this->program_id)
            && ! empty($this->intake_id);

        $uploadedReq = 0;
        $verifiedReq = 0;
        $checklist = [];

        foreach ($requiredTypes as $type) {
            $doc = $activeDocs->firstWhere('document_type', $type);
            $status = $doc ? $doc->statusEnum()->value : 'missing';
            if ($doc) {
                $uploadedReq++;
            }
            if ($status === 'verified') {
                $verifiedReq++;
            }
            $checklist[] = [
                'type' => $type,
                'label' => Document::DOCUMENT_TYPES[$type]['label'],
                'required' => true,
                'status' => $status,
                'document_id' => $doc?->id,
            ];
        }

        $rejectedCount = $activeDocs->filter(fn (Document $d) => $d->statusEnum()->value === 'rejected')->count();

        return [
            'profile_complete' => $profileComplete,
            'required_total' => count($requiredTypes),
            'required_uploaded' => $uploadedReq,
            'required_verified' => $verifiedReq,
            'total_active_documents' => $activeDocs->count(),
            'rejected_documents_count' => $rejectedCount,
            'is_ready_for_approval' => $profileComplete && $rejectedCount === 0,
            'checklist' => $checklist,
        ];
    }
}
