<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ExamPeriodResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();

        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'academic_year_id' => $this->academic_year_id,
            'semester_id' => $this->semester_id,
            'start_date' => $this->start_date?->format('Y-m-d'),
            'end_date' => $this->end_date?->format('Y-m-d'),
            'status' => $statusEnum->value,
            'status_label' => $statusEnum->label(),
            'is_terminal' => $statusEnum->isTerminal(),
            'allowed_transitions' => array_map(fn ($s) => $s->value, $statusEnum->allowedTransitions()),
            'papers_count' => isset($this->papers_count) ? (int) $this->papers_count : null,
            'academic_year' => $this->whenLoaded('academicYear', fn () => [
                'id' => $this->academicYear->id,
                'code' => $this->academicYear->code,
                'name' => $this->academicYear->name,
                'is_active' => (bool) $this->academicYear->is_active,
            ]),
            'semester' => $this->whenLoaded('semester', fn () => [
                'id' => $this->semester->id,
                'code' => $this->semester->code,
                'name' => $this->semester->name,
                'is_active' => (bool) $this->semester->is_active,
            ]),
            'creator' => $this->whenLoaded('creator', fn () => $this->creator ? [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
                'username' => $this->creator->username,
            ] : null),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
