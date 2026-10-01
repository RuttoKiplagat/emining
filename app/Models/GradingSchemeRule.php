<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class GradingSchemeRule extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'grading_scheme_id',
        'min_score',
        'max_score',
        'grade',
        'grade_point',
        'classification',
        'is_passing',
    ];

    protected $casts = [
        'min_score' => 'decimal:2',
        'max_score' => 'decimal:2',
        'grade_point' => 'decimal:2',
        'is_passing' => 'boolean',
    ];

    public function gradingScheme()
    {
        return $this->belongsTo(GradingScheme::class);
    }
}