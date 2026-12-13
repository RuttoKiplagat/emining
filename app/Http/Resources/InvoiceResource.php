<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $canonical = $this->canonicalStatus();
        $amountStr = Money::fromDecimalString($this->amount ?? '0.00');
        $paidStr = Money::fromDecimalString($this->amount_paid ?? '0.00');
        $subtotalStr = Money::compare($this->subtotal ?? '0.00', '0.00') > 0
            ? Money::fromDecimalString($this->subtotal)
            : $amountStr;
        $discountStr = Money::fromDecimalString($this->discount_amount ?? '0.00');
        $balanceStr = $this->status === 'cancelled'
            ? '0.00'
            : Money::maxZero(Money::sub($amountStr, $paidStr));

        $liveStudentName = $this->relationLoaded('student') && $this->student
            ? trim($this->student->first_name.' '.$this->student->last_name)
            : null;
        $liveAdmission = $this->relationLoaded('student') && $this->student
            ? $this->student->admission_number
            : null;

        return [
            'id' => $this->id,
            'invoice_number' => $this->invoice_number ?: 'INV-'.str_pad((string) $this->id, 6, '0', STR_PAD_LEFT),
            'student_account_id' => $this->student_account_id,
            'student_profile_id' => $this->student_profile_id,
            'program_id' => $this->program_id,
            'student_enrollment_id' => $this->student_enrollment_id,
            'fee_structure_id' => $this->fee_structure_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'description' => $this->description,
            'issue_date' => $this->issue_date?->format('Y-m-d') ?? $this->created_at?->format('Y-m-d'),
            'due_date' => $this->due_date?->format('Y-m-d'),
            'subtotal' => Money::toFloat($subtotalStr),
            'discount_amount' => Money::toFloat($discountStr),
            'amount' => Money::toFloat($amountStr),
            'amount_paid' => Money::toFloat($paidStr),
            'balance' => Money::toFloat($balanceStr),
            'currency' => $this->currency ?: 'KES',
            'status' => $canonical->value,
            'raw_status' => (string) $this->status,
            'status_label' => $canonical->label(),
            'is_overdue' => $this->isCurrentlyOverdue(),
            'is_modifiable_draft' => $canonical->isModifiableDraft(),
            'is_cancellable' => $canonical->isCancellable($paidStr),
            'is_additional_charge' => (bool) $this->is_additional_charge,
            'adjustment_reason' => $this->adjustment_reason,
            'notes' => $this->notes,
            'student_name' => $this->student_name_snapshot ?: $liveStudentName,
            'admission_number' => $this->admission_number_snapshot ?: $liveAdmission,
            'program_name' => $this->program_name_snapshot,
            'academic_year_name' => $this->academic_year_name_snapshot,
            'semester_name' => $this->semester_name_snapshot,
            'student_deleted' => $this->relationLoaded('student') && $this->student ? $this->student->trashed() : false,
            'items_count' => (int) ($this->items_count ?? ($this->relationLoaded('items') ? $this->items->count() : 0)),
            'payments_count' => (int) ($this->relationLoaded('allocations')
                ? $this->allocations->pluck('payment_id')->merge($this->relationLoaded('payments') ? $this->payments->pluck('id') : [])->unique()->count()
                : ($this->payments_count ?? ($this->relationLoaded('payments') ? $this->payments->count() : 0))),
            'student_account' => $this->whenLoaded('studentAccount', fn () => $this->studentAccount ? [
                'id' => $this->studentAccount->id,
                'account_number' => $this->studentAccount->account_number,
                'status' => $this->studentAccount->status instanceof \BackedEnum
                    ? $this->studentAccount->status->value
                    : (string) $this->studentAccount->status,
                'currency' => $this->studentAccount->currency,
            ] : null),
            'student' => $this->whenLoaded('student', fn () => $this->student ? [
                'id' => $this->student->id,
                'admission_number' => $this->student->admission_number,
                'full_name' => trim($this->student->first_name.' '.$this->student->last_name),
                'status' => $this->student->status instanceof \BackedEnum ? $this->student->status->value : (string) $this->student->status,
                'trashed' => $this->student->trashed(),
            ] : null),
            'program' => $this->whenLoaded('program', fn () => $this->program ? [
                'id' => $this->program->id,
                'code' => $this->program->code,
                'name' => $this->program->name,
            ] : null),
            'academic_year' => $this->whenLoaded('academicYear', fn () => $this->academicYear ? [
                'id' => $this->academicYear->id,
                'code' => $this->academicYear->code,
                'name' => $this->academicYear->name,
            ] : null),
            'semester' => $this->whenLoaded('semester', fn () => $this->semester ? [
                'id' => $this->semester->id,
                'code' => $this->semester->code,
                'name' => $this->semester->name,
            ] : null),
            'items' => InvoiceItemResource::collection($this->whenLoaded('items')),
            'payments' => $this->resolveCombinedPayments(),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? ['id' => $this->creator->id, 'name' => $this->creator->name] : null),
            'issuer' => $this->whenLoaded('issuer', fn () => $this->issuer ? ['id' => $this->issuer->id, 'name' => $this->issuer->name] : null),
            'canceller' => $this->whenLoaded('canceller', fn () => $this->canceller ? ['id' => $this->canceller->id, 'name' => $this->canceller->name] : null),
            'issued_at' => $this->issued_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancellation_reason' => $this->cancellation_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Merge immutable payment allocations with legacy direct payment links without double-counting.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveCombinedPayments(): array
    {
        $entries = [];
        $seenPaymentIds = [];

        if ($this->relationLoaded('allocations')) {
            foreach ($this->allocations as $alloc) {
                $pmt = $alloc->relationLoaded('payment') ? $alloc->payment : null;
                if ($pmt && $pmt->status !== 'completed') {
                    continue;
                }
                if ($pmt) {
                    $seenPaymentIds[] = (int) $pmt->id;
                }
                $entries[] = [
                    'id' => $pmt?->id ?? $alloc->payment_id,
                    'allocation_id' => $alloc->id,
                    'receipt_number' => $pmt?->receipt_number,
                    'reference_number' => $pmt?->reference_number,
                    'amount' => Money::toFloat($alloc->amount),
                    'payment_total_amount' => $pmt ? Money::toFloat($pmt->amount) : Money::toFloat($alloc->amount),
                    'payment_method' => $pmt?->payment_method,
                    'payment_method_label' => $pmt ? $pmt->methodLabel() : null,
                    'payment_date' => $pmt?->payment_date?->format('Y-m-d') ?? $alloc->allocated_at?->format('Y-m-d'),
                    'status' => $pmt?->status ?? 'completed',
                    'remarks' => $alloc->notes ?: $pmt?->remarks,
                    'processed_by' => $pmt && $pmt->relationLoaded('processor') ? $pmt->processor?->name : null,
                ];
            }
        }

        if ($this->relationLoaded('payments')) {
            foreach ($this->payments as $p) {
                if (in_array((int) $p->id, $seenPaymentIds, true) || $p->status !== 'completed') {
                    continue;
                }
                $entries[] = [
                    'id' => $p->id,
                    'allocation_id' => null,
                    'receipt_number' => $p->receipt_number,
                    'reference_number' => $p->reference_number,
                    'amount' => Money::toFloat($p->amount),
                    'payment_total_amount' => Money::toFloat($p->amount),
                    'payment_method' => $p->payment_method,
                    'payment_method_label' => $p->methodLabel(),
                    'payment_date' => $p->payment_date?->format('Y-m-d'),
                    'status' => $p->status,
                    'remarks' => $p->remarks,
                    'processed_by' => $p->relationLoaded('processor') ? $p->processor?->name : null,
                ];
            }
        }

        return $entries;
    }
}
