<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Traits\Auditable;

class AssessmentType extends Model 
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'name',
        'code',
        'default_weight',
        'is_active',
    ];
    
    protected $casts = [
        'is_active' => 'boolean',
        'default_weight' => 'decimal:2',
    ];
}