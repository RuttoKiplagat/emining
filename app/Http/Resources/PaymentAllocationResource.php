<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PaymentAllocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'payment_id' => $this->payment_id,
            'invoice_id' => $this->invoice_id,
            'student_profile_id' => $this->student_profile_id,
            'student_account_id' => $this->student_account_id,
            'amount' => Money::toFloat($this->amount),
            'allocated_at' => $this->allocated_at?->toIso8601String(),
            'notes' => $this->notes,
            'invoice' => $this->whenLoaded('invoice', fn () => $this->invoice ? [
                'id' => $this->invoice->id,
                'invoice_number' => $this->invoice->invoice_number ?: 'INV-'.str_pad((string) $this->invoice->id, 6, '0', STR_PAD_LEFT),
                'description' => $this->invoice->description,
                'amount' => Money::toFloat($this->invoice->amount),
                'amount_paid' => Money::toFloat($this->invoice->amount_paid),
                'balance' => Money::toFloat($this->invoice->balance),
                'status' => $this->invoice->canonicalStatus()->value,
                'status_label' => $this->invoice->canonicalStatus()->label(),
                'due_date' => $this->invoice->due_date?->format('Y-m-d'),
            ] : null),
            'allocator' => $this->whenLoaded('allocator', fn () => $this->allocator ? [
                'id' => $this->allocator->id,
                'name' => $this->allocator->name,
                'username' => $this->allocator->username,
            ] : null),
        ];
    }
}
