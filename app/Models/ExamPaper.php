<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;

class ExamPaper extends Model 
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'exam_period_id',
        'unit_id',
        'exam_date',
        'duration_minutes',
        'max_score',
        'weight',
        'status',
    ];
    
    protected $casts = [
        'exam_date' => 'date',
        'duration_minutes' => 'integer',
        'max_score' => 'decimal:2',
        'weight' => 'decimal:2',
    ];

    public function examPeriod()
    {
        return $this->belongsTo(ExamPeriod::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }
    
    public function marks()
    {
        return $this->hasMany(ExamMark::class);
    }
}