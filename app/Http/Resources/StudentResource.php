<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class StudentResource extends JsonResource {
    public function toArray(Request $request): array {
        $user = $request->user();
        $canViewSensitivePii = $user !== null && (
            $user->isSuperAdmin()
            || $user->hasPermission('students.view_all')
            || ($user->hasPermission('students.view_own') && (int) $user->id === (int) $this->user_id)
        );

        return [
            "id" => $this->id,
            "user_id" => $this->user_id,
            "admission_number" => $this->admission_number,
            "first_name" => $this->first_name,
            "last_name" => $this->last_name,
            "other_names" => $this->other_names,
            "email" => $this->whenLoaded("user", fn() => $this->user?->email),
            "date_of_birth" => $canViewSensitivePii ? $this->date_of_birth?->format("Y-m-d") : null,
            "gender" => $this->gender,
            "national_id" => $canViewSensitivePii ? $this->national_id : null,
            "phone" => $canViewSensitivePii ? $this->phone : null,
            "alternative_phone" => $canViewSensitivePii ? $this->alternative_phone : null,
            "address" => $canViewSensitivePii ? $this->address : null,
            "program_id" => $this->program_id,
            "program" => $this->whenLoaded("program"),
            "intake_id" => $this->intake_id,
            "intake" => $this->whenLoaded("intake"),
            "status" => $this->status,
            "guardians" => $this->when($canViewSensitivePii && $this->relationLoaded("guardians"), fn() => $this->guardians),
            "created_at" => $this->created_at,
        ];
    }
}
