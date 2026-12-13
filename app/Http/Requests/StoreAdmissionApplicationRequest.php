<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Document;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAdmissionApplicationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('save_as_draft') && is_string($this->input('save_as_draft'))) {
            $lower = strtolower(trim($this->input('save_as_draft')));
            if ($lower === 'true') {
                $this->merge(['save_as_draft' => true]);
            } elseif ($lower === 'false') {
                $this->merge(['save_as_draft' => false]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $docKeys = array_keys(Document::DOCUMENT_TYPES);

        return [
            'first_name' => ['required', 'string', 'max:100'],
            'last_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:150'],
            'phone' => ['required', 'string', 'max:50'],
            'alternative_phone' => ['nullable', 'string', 'max:50'],
            'dob' => ['required', 'date', 'before:today'],
            'gender' => ['required', Rule::in(['Male', 'Female', 'Other'])],
            'national_id' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:1000'],
            'previous_institution' => ['nullable', 'string', 'max:200'],
            'highest_qualification' => ['nullable', 'string', 'max:150'],
            'qualification_year' => ['nullable', 'integer', 'min:1950', 'max:'.((int) date('Y') + 1)],
            'qualification_grade' => ['nullable', 'string', 'max:50'],
            'guardian_name' => ['nullable', 'string', 'max:150'],
            'guardian_relationship' => ['nullable', 'string', 'max:50'],
            'guardian_phone' => ['nullable', 'string', 'max:50'],
            'guardian_email' => ['nullable', 'email', 'max:150'],
            'program_id' => ['required', 'integer', Rule::exists('programs', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'intake_id' => ['required', 'integer', Rule::exists('intakes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'academic_year_id' => ['nullable', 'integer', Rule::exists('academic_years', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'semester_id' => ['nullable', 'integer', Rule::exists('semesters', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'class_group_id' => ['nullable', 'integer', Rule::exists('classes', 'id')->whereNull('deleted_at')->where('is_active', true)],
            'save_as_draft' => ['sometimes', 'boolean'],
            'remarks' => ['nullable', 'string', 'max:1000'],
            'documents' => ['nullable', 'array', 'max:10'],
            'documents.*' => ['file', 'max:10240', 'mimes:pdf,jpg,jpeg,png'],
            'document_types' => ['nullable', 'array', 'max:10'],
            'document_types.*' => ['string', Rule::in($docKeys)],
        ];
    }
}
