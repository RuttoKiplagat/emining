<?php
namespace App\Models;

use App\Traits\Auditable;
use App\Enums\TeacherStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class TeacherProfile extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        "user_id", "employee_number", "first_name", "last_name", "other_names",
        "date_of_birth", "gender", "national_id", "phone", "address",
        "qualifications", "hire_date", "status"
    ];

    protected $casts = [
        "date_of_birth" => "date",
        "hire_date" => "date",
        "qualifications" => "array",
        "status" => TeacherStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, "department_teacher", "teacher_id", "department_id");
    }
}
