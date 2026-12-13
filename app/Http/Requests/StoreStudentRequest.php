<?php
namespace App\Http\Requests;
use App\Models\StudentProfile;
use Illuminate\Foundation\Http\FormRequest;

class StoreStudentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StudentProfile::class) ?? false;
    }
    public function rules(): array {
        return [
            "first_name" => "required|string|max:100",
            "last_name" => "required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email",
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "alternative_phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "program_id" => "required|exists:programs,id",
            "intake_id" => "required|exists:intakes,id",
            "guardians" => "nullable|array",
            "guardians.*.full_name" => "required_with:guardians|string|max:150",
            "guardians.*.relationship" => "required_with:guardians|string|max:50",
            "guardians.*.phone" => "required_with:guardians|string|max:50",
            "guardians.*.email" => "nullable|email",
            "guardians.*.is_primary" => "boolean",
            "guardians.*.is_emergency_contact" => "boolean",
        ];
    }
}
