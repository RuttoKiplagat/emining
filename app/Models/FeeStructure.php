<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class FeeStructure extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = [
        'name', 'program_id', 'academic_year_id', 'amount', 'type', 'is_active'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function program() { return $this->belongsTo(Program::class); }
    public function academicYear() { return $this->belongsTo(AcademicYear::class); }
}