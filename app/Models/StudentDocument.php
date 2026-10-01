<?php
namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentDocument extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        "student_profile_id", "document_type", "file_path", "original_name", "uploaded_by"
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "uploaded_by");
    }
}
