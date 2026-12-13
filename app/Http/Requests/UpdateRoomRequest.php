<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) ($this->user()?->isSuperAdmin() || $this->user()?->hasPermission('rooms.manage'));
    }

    public function rules(): array
    {
        $room = $this->route('room');

        return [
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('rooms', 'name')->ignore($room)],
            'code' => ['nullable', 'string', 'max:40'],
            'capacity' => ['sometimes', 'required', 'integer', 'min:1', 'max:5000'],
            'type' => ['sometimes', 'required', 'string', 'max:100'],
            'building' => ['nullable', 'string', 'max:120'],
            'floor' => ['nullable', 'string', 'max:50'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
