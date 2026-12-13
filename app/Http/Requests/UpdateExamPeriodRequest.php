<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateExamPeriodRequest extends FormRequest
{
    public function authorize(): bool
    {
        $period = $this->route('examPeriod');

        return $period && (bool) $this->user()?->can('update', $period);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:40'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:1000'],
            'academic_year_id' => ['sometimes', 'required', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['sometimes', 'required', 'integer', 'exists:semesters,id'],
            'start_date' => ['sometimes', 'required', 'date'],
            'end_date' => ['sometimes', 'required', 'date'],
            'status' => ['sometimes', 'string', 'in:draft,scheduled,active,completed,cancelled,locked'],
            'override_reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
