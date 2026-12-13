<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Invoice;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDraftInvoiceRequest extends FormRequest
{
    public function authorize(): bool
    {
        $invoice = $this->route('invoice');
        if ($invoice instanceof Invoice) {
            return $this->user()?->can('update', $invoice) ?? false;
        }

        return $this->user()?->can('generate', Invoice::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'program_id' => ['sometimes', 'nullable', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')],
            'academic_year_id' => ['sometimes', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')],
            'semester_id' => ['sometimes', 'nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')],
            'fee_structure_ids' => ['sometimes', 'required', 'array', 'min:1'],
            'fee_structure_ids.*' => ['integer', 'distinct', 'exists:fee_structures,id'],
            'quantities' => ['nullable', 'array'],
            'quantities.*' => ['integer', 'min:1', 'max:100'],
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'is_additional_charge' => ['sometimes', 'boolean'],
            'adjustment_reason' => ['nullable', 'string', 'max:500'],
            'description' => ['sometimes', 'required', 'string', 'max:255'],
            'issue_date' => ['nullable', 'date'],
            'due_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ];
    }
}
