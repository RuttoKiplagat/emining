<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Document */
class DocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();
        $meta = Document::DOCUMENT_TYPES[$this->document_type] ?? null;

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'admission_application_id' => $this->admission_application_id,
            'uploader_id' => $this->uploader_id,
            'document_type' => $this->document_type,
            'document_type_label' => $meta['label'] ?? ucwords(str_replace('_', ' ', (string) $this->document_type)),
            'required_for_admission' => (bool) ($meta['required_for_admission'] ?? false),
            'file_name' => $this->file_name,
            'mime_type' => $this->mime_type,
            'size' => (int) $this->size,
            'is_verified' => (bool) ($this->is_verified || $statusEnum->value === 'verified'),
            'verification_status' => $statusEnum->value,
            'verification_status_label' => $statusEnum->label(),
            'verified_by' => $this->verified_by,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'rejected_by' => $this->rejected_by,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'rejection_reason' => $this->rejection_reason,
            'replaced_by_document_id' => $this->replaced_by_document_id,
            'version' => (int) ($this->version ?? 1),
            'notes' => $this->notes,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'username' => $this->user->username,
                'email' => $this->user->email,
            ] : null),
            'uploader' => $this->whenLoaded('uploader', fn () => $this->uploader ? [
                'id' => $this->uploader->id,
                'name' => $this->uploader->name,
                'username' => $this->uploader->username,
            ] : null),
            'verified_by_user' => $this->whenLoaded('verifiedBy', fn () => $this->verifiedBy ? [
                'id' => $this->verifiedBy->id,
                'name' => $this->verifiedBy->name,
                'username' => $this->verifiedBy->username,
            ] : null),
            'rejected_by_user' => $this->whenLoaded('rejectedBy', fn () => $this->rejectedBy ? [
                'id' => $this->rejectedBy->id,
                'name' => $this->rejectedBy->name,
                'username' => $this->rejectedBy->username,
            ] : null),
            'application' => $this->whenLoaded('admissionApplication', fn () => $this->admissionApplication ? [
                'id' => $this->admissionApplication->id,
                'reference_number' => $this->admissionApplication->reference_number,
                'applicant_name' => trim(($this->admissionApplication->first_name ?? '').' '.($this->admissionApplication->last_name ?? '')),
                'status' => $this->admissionApplication->status,
            ] : null),
        ];
    }
}
