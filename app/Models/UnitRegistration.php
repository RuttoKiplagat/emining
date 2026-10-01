<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UnitRegistration extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'student_profile_id',
        'academic_year_id',
        'semester_id',
        'status',
        'submitted_at',
        'approved_at',
        'approved_by',
        'remarks',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'approved_at' => 'datetime',
    ];

    public function studentProfile() { return $this->belongsTo(StudentProfile::class); }
    public function academicYear() { return $this->belongsTo(AcademicYear::class); }
    public function semester() { return $this->belongsTo(Semester::class); }
    public function approvedBy() { return $this->belongsTo(User::class, 'approved_by'); }

    public function items()
    {
        return $this->hasMany(UnitRegistrationItem::class);
    }
}