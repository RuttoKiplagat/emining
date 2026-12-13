<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Semester extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'academic_year_id',
        'code',
        'name',
        'start_date',
        'end_date',
        'is_active',
        'is_current',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'is_active' => 'boolean',
        'is_current' => 'boolean',
    ];

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function classes()
    {
        return $this->hasMany(ClassGroup::class, 'semester_id');
    }

    public function unitRegistrations()
    {
        return $this->hasMany(UnitRegistration::class, 'semester_id');
    }

    public function feeStructures()
    {
        return $this->hasMany(FeeStructure::class, 'semester_id');
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class, 'semester_id');
    }
}
