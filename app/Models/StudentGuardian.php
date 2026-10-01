<?php
namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentGuardian extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        "student_profile_id", "full_name", "relationship", "phone",
        "alternative_phone", "email", "address", "is_primary", "is_emergency_contact"
    ];

    protected $casts = [
        "is_primary" => "boolean",
        "is_emergency_contact" => "boolean",
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }
}
