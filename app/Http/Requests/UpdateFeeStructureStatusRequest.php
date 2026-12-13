<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\FeeStructure;
use Illuminate\Foundation\Http\FormRequest;

class UpdateFeeStructureStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $fee = $this->route('feeStructure') ?? $this->route('fee_structure');
        if ($fee instanceof FeeStructure) {
            return $this->user()?->can('updateStatus', $fee) ?? false;
        }

        return $this->user()?->can('manage', FeeStructure::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
