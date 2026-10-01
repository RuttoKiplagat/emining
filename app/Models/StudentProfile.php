<?php
namespace App\Models;

use App\Traits\Auditable;
use App\Enums\StudentStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StudentProfile extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        "user_id", "admission_number", "first_name", "last_name", "other_names",
        "date_of_birth", "gender", "national_id", "phone", "alternative_phone",
        "address", "program_id", "intake_id", "status"
    ];

    protected $casts = [
        "date_of_birth" => "date",
        "status" => StudentStatus::class,
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function guardians(): HasMany
    {
        return $this->hasMany(StudentGuardian::class);
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(StudentStatusHistory::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StudentDocument::class);
    }

    public function classes()
    {
        return $this->belongsToMany(ClassGroup::class, 'class_student')
            ->withPivot('status')
            ->withTimestamps();
    }

    public function unitRegistrations(): HasMany
    {
        return $this->hasMany(UnitRegistration::class);
    }
}
