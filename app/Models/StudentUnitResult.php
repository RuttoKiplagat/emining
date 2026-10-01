<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentUnitResult extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'student_profile_id',
        'unit_id',
        'semester_id',
        'coursework_score',
        'exam_score',
        'total_score',
        'grade',
        'grade_point',
        'credit_hours',
        'credit_points',
        'result_status',
        'is_published',
        'approved_by',
        'approved_at',
    ];

    protected $casts = [
        'coursework_score' => 'decimal:2',
        'exam_score' => 'decimal:2',
        'total_score' => 'decimal:2',
        'grade_point' => 'decimal:2',
        'credit_hours' => 'decimal:2',
        'credit_points' => 'decimal:2',
        'is_published' => 'boolean',
        'approved_at' => 'datetime',
    ];

    public function studentProfile()
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}