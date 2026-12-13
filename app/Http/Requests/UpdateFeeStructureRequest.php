<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\FeeType;
use App\Models\FeeStructure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateFeeStructureRequest extends FormRequest
{
    public function authorize(): bool
    {
        $fee = $this->route('feeStructure') ?? $this->route('fee_structure');
        if ($fee instanceof FeeStructure) {
            return $this->user()?->can('update', $fee) ?? false;
        }

        return $this->user()?->can('manage', FeeStructure::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:50'],
            'name' => ['sometimes', 'required', 'string', 'max:150'],
            'program_id' => ['nullable', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')],
            'academic_year_id' => ['nullable', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')],
            'intake_id' => ['nullable', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')],
            'amount' => ['sometimes', 'required', 'numeric', 'min:0', 'max:99999999.99'],
            'currency' => ['nullable', 'string', 'max:10'],
            'type' => ['sometimes', 'required', Rule::in(FeeType::values())],
            'is_mandatory' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['nullable', 'date'],
            'effective_to' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
