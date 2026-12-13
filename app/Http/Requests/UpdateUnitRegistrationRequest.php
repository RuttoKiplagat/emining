<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateUnitRegistrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        $registration = $this->route('unit_registration') ?? $this->route('unitRegistration');

        return $registration ? ($this->user()?->can('update', $registration) ?? false) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'unit_ids' => ['sometimes', 'required', 'array', 'min:1'],
            'unit_ids.*' => ['integer', 'exists:units,id'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
