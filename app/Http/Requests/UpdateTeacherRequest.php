<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
use App\Enums\TeacherStatus;
use Illuminate\Validation\Rules\Enum;
class UpdateTeacherRequest extends FormRequest {
    public function authorize(): bool {
        return $this->user()?->can('update', $this->route('teacher')) ?? false;
    }
    public function rules(): array {
        $teacherId = $this->route("teacher")->user_id;
        $profileId = $this->route("teacher")->id;
        $rules = [
            "employee_number" => "sometimes|required|string|unique:teacher_profiles,employee_number,".$profileId,
            "first_name" => "sometimes|required|string|max:100",
            "last_name" => "sometimes|required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email,".$teacherId,
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "hire_date" => "nullable|date",
            "status" => ["sometimes", "required", new Enum(TeacherStatus::class)],
            "department_ids" => "nullable|array",
            "department_ids.*" => "exists:departments,id",
        ];

        if (!$this->user()->hasPermission("teachers.manage")) {
            unset($rules["employee_number"], $rules["status"], $rules["department_ids"], $rules["department_ids.*"]);
        }

        return $rules;
    }
}
