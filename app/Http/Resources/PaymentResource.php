<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\PaymentVerificationStatus;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $amountStr = Money::fromDecimalString($this->amount ?? '0.00');
        $allocatedStr = Money::fromDecimalString($this->allocated_amount ?? '0.00');
        $methodStr = (string) ($this->payment_method ?: 'cash');
        $statusStr = (string) ($this->status ?: PaymentStatus::COMPLETED->value);

        $hasAllocations = ($this->allocations_count ?? ($this->relationLoaded('allocations') ? $this->allocations->count() : 0)) > 0;
        if (! $hasAllocations && ! Money::isPositive($allocatedStr) && $this->invoice_id === null && ! Money::isPositive($this->unallocated_amount ?? '0.00')) {
            $unallocatedStr = $statusStr === PaymentStatus::COMPLETED->value ? $amountStr : '0.00';
        } elseif ($this->unallocated_amount !== null && (Money::isPositive($this->unallocated_amount) || Money::isPositive($allocatedStr) || $this->invoice_id !== null)) {
            $unallocatedStr = Money::fromDecimalString($this->unallocated_amount);
        } else {
            $unallocatedStr = Money::maxZero(Money::sub($amountStr, $allocatedStr));
        }

        $liveStudentName = $this->relationLoaded('student') && $this->student
            ? trim($this->student->first_name.' '.$this->student->last_name)
            : null;
        $liveAdmission = $this->relationLoaded('student') && $this->student
            ? $this->student->admission_number
            : null;

        $allocationState = Money::compare($allocatedStr, '0.00') <= 0
            ? 'unallocated'
            : (Money::compare($unallocatedStr, '0.00') <= 0 ? 'allocated' : 'partial');

        return [
            'id' => $this->id,
            'receipt_number' => $this->receipt_number ?: 'RCP-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'student_account_id' => $this->student_account_id,
            'student_profile_id' => $this->student_profile_id,
            'invoice_id' => $this->invoice_id,
            'amount' => Money::toFloat($amountStr),
            'allocated_amount' => Money::toFloat($allocatedStr),
            'unallocated_amount' => Money::toFloat($unallocatedStr),
            'allocation_state' => $allocationState,
            'currency' => $this->currency ?: 'KES',
            'payment_method' => $methodStr,
            'payment_method_label' => PaymentMethod::tryFrom($methodStr)?->label() ?? ucfirst(str_replace('_', ' ', $methodStr)),
            'provider' => $this->provider ?: ($methodStr === PaymentMethod::MPESA_STK->value || $methodStr === PaymentMethod::MPESA_C2B->value ? $methodStr : 'manual'),
            'reference_number' => $this->reference_number,
            'external_reference' => $this->external_reference,
            'payer_phone' => $this->payer_phone,
            'payer_name' => $this->payer_name,
            'verification_status' => $this->verification_status ?: PaymentVerificationStatus::MANUAL_ENTRY->value,
            'verification_label' => PaymentVerificationStatus::labelFor($this->verification_status),
            'verified_at' => $this->verified_at?->toIso8601String(),
            'reconciled_at' => $this->reconciled_at?->toIso8601String(),
            'status' => $statusStr,
            'status_label' => PaymentStatus::tryFrom($statusStr)?->label() ?? ucfirst($statusStr),
            'payment_date' => $this->payment_date?->format('Y-m-d'),
            'recorded_at' => $this->recorded_at?->toIso8601String() ?? $this->created_at?->toIso8601String(),
            'description' => $this->description,
            'remarks' => $this->remarks,
            'student_name' => $this->student_name_snapshot ?: $liveStudentName,
            'admission_number' => $this->admission_number_snapshot ?: $liveAdmission,
            'student_deleted' => $this->relationLoaded('student') && $this->student ? $this->student->trashed() : false,
            'allocations_count' => (int) ($this->allocations_count ?? ($this->relationLoaded('allocations') ? $this->allocations->count() : 0)),
            'can_allocate' => $statusStr === PaymentStatus::COMPLETED->value && Money::isPositive($unallocatedStr),
            'student_account' => $this->whenLoaded('studentAccount', fn () => $this->studentAccount ? [
                'id' => $this->studentAccount->id,
                'account_number' => $this->studentAccount->account_number,
                'balance' => Money::toFloat($this->studentAccount->balance ?? '0.00'),
                'currency' => $this->studentAccount->currency,
                'status' => $this->studentAccount->status instanceof \BackedEnum
                    ? $this->studentAccount->status->value
                    : (string) $this->studentAccount->status,
            ] : null),
            'student' => $this->whenLoaded('student', fn () => $this->student ? [
                'id' => $this->student->id,
                'admission_number' => $this->student->admission_number,
                'full_name' => trim($this->student->first_name.' '.$this->student->last_name),
                'program_name' => $this->student->relationLoaded('program') && $this->student->program
                    ? "{$this->student->program->code} — {$this->student->program->name}"
                    : null,
                'trashed' => $this->student->trashed(),
            ] : null),
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice ? [
                'id' => $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number ?: 'INV-'.str_pad((string) $this->invoice->id, 6, '0', STR_PAD_LEFT),
                'description' => $this->invoice->description,
            ] : null),
            'allocations' => PaymentAllocationResource::collection($this->whenLoaded('allocations')),
            'processor' => $this->whenLoaded('processor', fn () => $this->processor ? [
                'id' => $this->processor->id,
                'name' => $this->processor->name,
                'username' => $this->processor->username,
            ] : null),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'username' => $this->creator->username,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
