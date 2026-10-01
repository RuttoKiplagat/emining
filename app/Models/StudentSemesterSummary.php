<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentSemesterSummary extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'student_profile_id',
        'semester_id',
        'credits_attempted',
        'credits_earned',
        'quality_points',
        'semester_gpa',
        'cumulative_credits_attempted',
        'cumulative_credits_earned',
        'cumulative_quality_points',
        'cumulative_gpa',
        'academic_standing',
        'is_frozen_transcript',
    ];

    protected $casts = [
        'credits_attempted' => 'decimal:2',
        'credits_earned' => 'decimal:2',
        'quality_points' => 'decimal:2',
        'semester_gpa' => 'decimal:2',
        'cumulative_credits_attempted' => 'decimal:2',
        'cumulative_credits_earned' => 'decimal:2',
        'cumulative_quality_points' => 'decimal:2',
        'cumulative_gpa' => 'decimal:2',
        'is_frozen_transcript' => 'boolean',
    ];

    public function studentProfile()
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }
}