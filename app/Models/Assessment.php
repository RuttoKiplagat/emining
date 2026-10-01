<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;

class Assessment extends Model 
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'teacher_assignment_id',
        'assessment_type_id',
        'title',
        'max_score',
        'weight',
        'due_date',
        'status',
    ];
    
    protected $casts = [
        'max_score' => 'decimal:2',
        'weight' => 'decimal:2',
        'due_date' => 'date',
    ];

    public function teacherAssignment()
    {
        return $this->belongsTo(TeacherAssignment::class);
    }

    public function assessmentType()
    {
        return $this->belongsTo(AssessmentType::class);
    }
    
    public function scores()
    {
        return $this->hasMany(AssessmentScore::class);
    }
}