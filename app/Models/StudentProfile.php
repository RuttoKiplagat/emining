<?php

namespace App\Models;

use App\Enums\StudentStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentProfile extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id', 'admission_number', 'first_name', 'last_name', 'other_names',
        'date_of_birth', 'gender', 'national_id', 'phone', 'alternative_phone',
        'address', 'program_id', 'intake_id', 'status',
    ];

    protected $casts = [
        'date_of_birth' => 'date',
        'status' => StudentStatus::class,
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

    public function enrollments(): HasMany
    {
        return $this->hasMany(StudentEnrollment::class);
    }

    public function activeEnrollment(): HasOne
    {
        return $this->hasOne(StudentEnrollment::class)
            ->where('status', 'active')
            ->latestOfMany();
    }

    public function studentAccount(): HasOne
    {
        return $this->hasOne(StudentAccount::class, 'student_profile_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'student_profile_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'student_profile_id');
    }

    public function examMarks(): HasMany
    {
        return $this->hasMany(ExamMark::class, 'student_profile_id');
    }

    public function unitResults(): HasMany
    {
        return $this->hasMany(StudentUnitResult::class, 'student_profile_id');
    }
}
