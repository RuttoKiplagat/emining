<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
use App\Enums\StudentStatus;
use Illuminate\Validation\Rules\Enum;
class UpdateStudentRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        $studentId = $this->route("student")->user_id;
        $rules = [
            "first_name" => "sometimes|required|string|max:100",
            "last_name" => "sometimes|required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email,".$studentId,
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "alternative_phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "program_id" => "sometimes|required|exists:programs,id",
            "intake_id" => "sometimes|required|exists:intakes,id",
            "status" => ["sometimes", "required", new Enum(StudentStatus::class)],
            "status_reason" => "nullable|string",
            "guardians" => "nullable|array",
            "guardians.*.full_name" => "required_with:guardians|string|max:150",
            "guardians.*.relationship" => "required_with:guardians|string|max:50",
            "guardians.*.phone" => "required_with:guardians|string|max:50",
        ];

        if (!$this->user()->hasPermission("students.update")) {
            unset($rules["program_id"], $rules["intake_id"], $rules["status"], $rules["status_reason"]);
        }

        return $rules;
    }
}
