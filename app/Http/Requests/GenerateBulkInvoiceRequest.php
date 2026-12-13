<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateBulkInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('generate', Invoice::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'student_profile_ids' => ['nullable', 'array'],
            'student_profile_ids.*' => ['integer', 'distinct', Rule::exists('student_profiles', 'id')->whereNull('deleted_at')],
            'program_id' => ['nullable', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')],
            'academic_year_id' => ['required', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')],
            'intake_id' => ['nullable', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')],
            'fee_structure_ids' => ['nullable', 'array'],
            'fee_structure_ids.*' => ['integer', 'distinct', 'exists:fee_structures,id'],
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['integer', 'min:1', 'max:100'],
            'include_optional' => ['sometimes', 'boolean'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'is_additional_charge' => ['sometimes', 'boolean'],
            'adjustment_reason' => ['nullable', 'string', 'max:500'],
            'description' => ['nullable', 'string', 'max:255'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date', 'after_or_equal:issue_date'],
            'save_as_draft' => ['sometimes', 'boolean'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
