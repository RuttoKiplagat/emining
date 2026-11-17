<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateUnitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $unit = $this->route('unit');
        $id = is_object($unit) ? $unit->id : $unit;

        return [
            'department_id' => ['required', 'exists:departments,id'],
            'code' => ['required', 'string', 'max:255', Rule::unique('units', 'code')->ignore($id)->withoutTrashed()],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'credit_hours' => ['required', 'integer', 'min:1'],
            'type' => ['required', 'string', 'max:255'],
            'is_active' => ['boolean'],
        ];
    }
}