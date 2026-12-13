<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
class StoreTeacherRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            "employee_number" => "required|string|unique:teacher_profiles,employee_number|unique:users,username",
            "first_name" => "required|string|max:100",
            "last_name" => "required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email",
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "hire_date" => "nullable|date",
            "department_ids" => "nullable|array",
            "department_ids.*" => "exists:departments,id",
        ];
    }
}
