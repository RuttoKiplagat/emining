<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplementarySpecialExam extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'student_unit_result_id',
        'student_profile_id',
        'unit_id',
        'exam_period_id',
        'exam_type',
        'previous_score',
        'new_score',
        'capped_grade',
        'approval_status',
    ];

    protected $casts = [
        'previous_score' => 'decimal:2',
        'new_score' => 'decimal:2',
    ];

    public function result()
    {
        return $this->belongsTo(StudentUnitResult::class, 'student_unit_result_id');
    }

    public function studentProfile()
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function examPeriod()
    {
        return $this->belongsTo(ExamPeriod::class);
    }
}