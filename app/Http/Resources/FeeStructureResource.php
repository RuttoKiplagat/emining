<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Enums\FeeType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FeeStructureResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $typeValue = $this->type instanceof FeeType ? $this->type->value : (string) $this->type;
        $typeEnum = FeeType::tryFrom($typeValue);
        $invoicesCount = (int) ($this->invoices_count ?? ($this->relationLoaded('invoices') ? $this->invoices->count() : 0));

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'amount' => round((float) $this->amount, 2),
            'currency' => $this->currency ?: 'KES',
            'type' => $typeValue,
            'type_label' => $typeEnum?->label() ?? ucfirst($typeValue),
            'is_mandatory' => (bool) $this->is_mandatory,
            'is_active' => (bool) $this->is_active,
            'effective_from' => $this->effective_from?->format('Y-m-d'),
            'effective_to' => $this->effective_to?->format('Y-m-d'),
            'program_id' => $this->program_id,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'intake_id' => $this->intake_id,
            'invoices_count' => $invoicesCount,
            'has_invoices' => $invoicesCount > 0,
            'program' => $this->whenLoaded('program', fn () => $this->program ? [
                'id' => $this->program->id,
                'code' => $this->program->code,
                'name' => $this->program->name,
                'level' => $this->program->level,
                'is_active' => (bool) $this->program->is_active,
            ] : null),
            'academic_year' => $this->whenLoaded('academicYear', fn () => $this->academicYear ? [
                'id' => $this->academicYear->id,
                'code' => $this->academicYear->code,
                'name' => $this->academicYear->name,
                'is_current' => (bool) $this->academicYear->is_current,
                'is_active' => (bool) $this->academicYear->is_active,
            ] : null),
            'semester' => $this->whenLoaded('semester', fn () => $this->semester ? [
                'id' => $this->semester->id,
                'academic_year_id' => $this->semester->academic_year_id,
                'code' => $this->semester->code,
                'name' => $this->semester->name,
                'is_current' => (bool) $this->semester->is_current,
                'is_active' => (bool) $this->semester->is_active,
            ] : null),
            'intake' => $this->whenLoaded('intake', fn () => $this->intake ? [
                'id' => $this->intake->id,
                'academic_year_id' => $this->intake->academic_year_id,
                'name' => $this->intake->name,
                'is_active' => (bool) $this->intake->is_active,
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
