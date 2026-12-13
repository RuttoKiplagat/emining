<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\StudentAccountStatus;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StudentAccountResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusValue = $this->status instanceof StudentAccountStatus
            ? $this->status->value
            : (string) ($this->status ?: StudentAccountStatus::ACTIVE->value);
        $statusEnum = StudentAccountStatus::tryFrom($statusValue);

        return [
            'id' => $this->id,
            'student_profile_id' => $this->student_profile_id,
            'account_number' => $this->account_number,
            'currency' => $this->currency ?: 'KES',
            'total_billed' => Money::toFloat($this->total_billed ?? '0.00'),
            'total_paid' => Money::toFloat($this->total_paid ?? '0.00'),
            'balance' => Money::toFloat($this->balance ?? '0.00'),
            'credit_balance' => Money::toFloat($this->credit_balance ?? '0.00'),
            'status' => $statusValue,
            'status_label' => $statusEnum?->label() ?? ucfirst($statusValue),
            'remarks' => $this->remarks,
            'last_billed_at' => $this->last_billed_at?->toIso8601String(),
            'last_paid_at' => $this->last_paid_at?->toIso8601String(),
            'last_recalculated_at' => $this->last_recalculated_at?->toIso8601String(),
            'invoices_count' => (int) ($this->invoices_count ?? 0),
            'payments_count' => (int) ($this->payments_count ?? 0),
            'student' => $this->whenLoaded('student', fn () => $this->student ? [
                'id' => $this->student->id,
                'admission_number' => $this->student->admission_number,
                'first_name' => $this->student->first_name,
                'last_name' => $this->student->last_name,
                'full_name' => trim($this->student->first_name.' '.$this->student->last_name),
                'status' => $this->student->status instanceof \BackedEnum
                    ? $this->student->status->value
                    : (string) $this->student->status,
                'program_id' => $this->student->program_id,
                'email' => $this->student->relationLoaded('user') ? $this->student->user?->email : null,
                'program' => $this->student->relationLoaded('program') && $this->student->program ? [
                    'id' => $this->student->program->id,
                    'code' => $this->student->program->code,
                    'name' => $this->student->program->name,
                    'level' => $this->student->program->level,
                ] : null,
                'active_enrollment' => $this->student->relationLoaded('activeEnrollment') && $this->student->activeEnrollment ? [
                    'id' => $this->student->activeEnrollment->id,
                    'status' => $this->student->activeEnrollment->status instanceof \BackedEnum
                        ? $this->student->activeEnrollment->status->value
                        : (string) $this->student->activeEnrollment->status,
                    'academic_year' => $this->student->activeEnrollment->relationLoaded('academicYear')
                        ? $this->student->activeEnrollment->academicYear?->name
                        : null,
                ] : null,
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
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
