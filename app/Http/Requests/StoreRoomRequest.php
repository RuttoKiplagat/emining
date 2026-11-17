<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->hasPermission('rooms.manage');
    }

    public function rules(): array
    {
        return [
            'name' => 'required|string|max:255|unique:rooms,name',
            'capacity' => 'required|integer|min:1',
            'type' => 'required|string|max:100',
            'is_active' => 'boolean'
        ];
    }
}
