<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class StudentResource extends JsonResource {
    public function toArray(Request $request): array {
        return [
            "id" => $this->id,
            "user_id" => $this->user_id,
            "admission_number" => $this->admission_number,
            "first_name" => $this->first_name,
            "last_name" => $this->last_name,
            "other_names" => $this->other_names,
            "email" => $this->whenLoaded("user", fn() => $this->user->email),
            "date_of_birth" => $this->date_of_birth?->format("Y-m-d"),
            "gender" => $this->gender,
            "national_id" => $this->national_id,
            "phone" => $this->phone,
            "alternative_phone" => $this->alternative_phone,
            "address" => $this->address,
            "program_id" => $this->program_id,
            "program" => $this->whenLoaded("program"),
            "intake_id" => $this->intake_id,
            "intake" => $this->whenLoaded("intake"),
            "status" => $this->status,
            "guardians" => $this->whenLoaded("guardians"),
            "created_at" => $this->created_at,
        ];
    }
}
