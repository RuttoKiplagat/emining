<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProgramRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $prog = $this->route('program');
        $id = is_object($prog) ? $prog->id : $prog;

        return [
            'department_id' => ['required', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:255', Rule::unique('programs', 'code')->ignore($id)->withoutTrashed()],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'duration_months' => ['required', 'integer', 'min:1'],
            'level' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }
}