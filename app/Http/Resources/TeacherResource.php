<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class TeacherResource extends JsonResource {
    public function toArray(Request $request): array {
        return [
            "id" => $this->id,
            "user_id" => $this->user_id,
            "employee_number" => $this->employee_number,
            "first_name" => $this->first_name,
            "last_name" => $this->last_name,
            "other_names" => $this->other_names,
            "email" => $this->whenLoaded("user", fn() => $this->user?->email),
            "date_of_birth" => $this->date_of_birth?->format("Y-m-d"),
            "gender" => $this->gender,
            "national_id" => $this->national_id,
            "phone" => $this->phone,
            "address" => $this->address,
            "qualifications" => $this->qualifications,
            "hire_date" => $this->hire_date?->format("Y-m-d"),
            "status" => $this->status,
            "departments" => $this->whenLoaded("departments"),
            "created_at" => $this->created_at,
        ];
    }
}
