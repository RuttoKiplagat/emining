<?php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StudentStatusHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        "student_profile_id", "old_status", "new_status", "reason", "changed_by"
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, "student_profile_id");
    }

    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, "changed_by");
    }
}
