<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateProgramStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $program = $this->route('program');
        return $program ? ($this->user()?->can('update', $program) ?? false) : false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'is_active.required' => 'Program status (is_active) is required.',
            'is_active.boolean' => 'Program status must be true or false.',
        ];
    }
}
