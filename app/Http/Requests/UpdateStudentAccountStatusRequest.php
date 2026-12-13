<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\StudentAccountStatus;
use App\Models\StudentAccount;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateStudentAccountStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage', StudentAccount::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(StudentAccountStatus::values())],
            'remarks' => ['nullable', 'string', 'max:500'],
        ];
    }
}
