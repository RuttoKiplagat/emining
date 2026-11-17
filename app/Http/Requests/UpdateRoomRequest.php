<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('rooms.manage');
    }

    public function rules(): array
    {
        return [
            'name' => 'sometimes|required|string|max:255|unique:rooms,name,' . $this->route('room'),
            'capacity' => 'sometimes|required|integer|min:1',
            'type' => 'sometimes|required|string|max:100',
            'is_active' => 'boolean'
        ];
    }
}
