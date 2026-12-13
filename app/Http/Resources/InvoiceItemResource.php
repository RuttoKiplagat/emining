<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\FeeType;
use App\Support\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InvoiceItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $cat = (string) ($this->category ?: 'other');

        return [
            'id' => $this->id,
            'invoice_id' => $this->invoice_id,
            'fee_structure_id' => $this->fee_structure_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'fee_code' => $this->fee_code_snapshot,
            'description' => $this->description,
            'category' => $cat,
            'category_label' => FeeType::tryFrom($cat)?->label() ?? ucfirst($cat),
            'quantity' => (int) ($this->quantity ?? 1),
            'unit_amount' => Money::toFloat($this->unit_amount),
            'total_amount' => Money::toFloat($this->total_amount),
            'academic_year' => $this->whenLoaded('academicYear', fn () => $this->academicYear ? [
                'id' => $this->academicYear->id,
                'name' => $this->academicYear->name,
            ] : null),
            'semester' => $this->whenLoaded('semester', fn () => $this->semester ? [
                'id' => $this->semester->id,
                'name' => $this->semester->name,
            ] : null),
        ];
    }
}
