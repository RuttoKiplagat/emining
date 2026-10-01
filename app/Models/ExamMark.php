<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;

class ExamMark extends Model 
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'exam_paper_id',
        'student_profile_id',
        'score',
        'is_absent',
        'irregularity_reported',
        'remarks',
    ];
    
    protected $casts = [
        'score' => 'decimal:2',
        'is_absent' => 'boolean',
        'irregularity_reported' => 'boolean',
    ];

    public function examPaper()
    {
        return $this->belongsTo(ExamPaper::class);
    }

    public function student()
    {
        return $this->belongsTo(StudentProfile::class, 'student_profile_id');
    }
}