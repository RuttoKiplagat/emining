<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;

class ExamPeriod extends Model 
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'name',
        'academic_year_id',
        'semester_id',
        'start_date',
        'end_date',
        'status',
    ];
    
    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }
    
    public function papers()
    {
        return $this->hasMany(ExamPaper::class);
    }
}