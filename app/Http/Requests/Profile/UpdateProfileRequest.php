<?php

declare(strict_types=1);

namespace App\Http\Requests\Profile;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    /**
     * Any authenticated user may update their own permitted profile fields.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Validation rules strictly whitelisting permitted self-service fields
     * and explicitly prohibiting restricted account/role/academic attributes.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $user = $this->user();
        $hasStudentProfile = $user?->studentProfile()->exists() ?? false;
        $hasTeacherProfile = $user?->teacherProfile()->exists() ?? false;

        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:255'],
            'email' => [
                'nullable',
                'email:rfc',
                'max:255',
                Rule::unique('users', 'email')->ignore($user?->id),
            ],

            // Restricted account, privilege, and institutional fields are strictly prohibited
            'username' => ['prohibited'],
            'roles' => ['prohibited'],
            'role_ids' => ['prohibited'],
            'permissions' => ['prohibited'],
            'is_active' => ['prohibited'],
            'password' => ['prohibited'],
            'must_change_password' => ['prohibited'],
            'admission_number' => ['prohibited'],
            'employee_number' => ['prohibited'],
            'program_id' => ['prohibited'],
            'department_id' => ['prohibited'],
            'class_id' => ['prohibited'],
            'class_group_id' => ['prohibited'],
            'admission_date' => ['prohibited'],
            'intake_id' => ['prohibited'],
            'status' => ['prohibited'],
            'hire_date' => ['prohibited'],
            'department_ids' => ['prohibited'],
            'user_id' => ['prohibited'],
            'national_id' => ['prohibited'],
        ];

        if ($hasStudentProfile || $hasTeacherProfile) {
            $rules['phone'] = ['nullable', 'string', 'max:50', 'regex:/^[0-9+\-\s()]*$/'];
            $rules['address'] = ['nullable', 'string', 'max:500'];
        }

        if ($hasStudentProfile) {
            $rules['alternative_phone'] = ['nullable', 'string', 'max:50', 'regex:/^[0-9+\-\s()]*$/'];
        }

        return $rules;
    }

    /**
     * Custom user-friendly validation messages.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Full name is required.',
            'name.min' => 'Full name must be at least 2 characters.',
            'email.email' => 'Please enter a valid email address.',
            'email.unique' => 'This email address is already in use by another account.',
            'phone.regex' => 'Phone number may only contain digits, spaces, parentheses, plus, and hyphen characters.',
            'alternative_phone.regex' => 'Alternative phone number may only contain digits, spaces, parentheses, plus, and hyphen characters.',
            '*.prohibited' => 'The :attribute field cannot be modified from your profile.',
        ];
    }
}
