<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Program extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'department_id',
        'code',
        'name',
        'description',
        'duration_months',
        'level',
        'is_active',
    ];

    protected $casts = [
        'duration_months' => 'integer',
        'is_active' => 'boolean',
    ];

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function studentProfiles()
    {
        return $this->hasMany(StudentProfile::class);
    }

    public function classGroups()
    {
        return $this->hasMany(ClassGroup::class, 'program_id');
    }

    public function feeStructures()
    {
        return $this->hasMany(FeeStructure::class, 'program_id');
    }

    public function admissionApplications()
    {
        return $this->hasMany(AdmissionApplication::class, 'program_id');
    }

    public function units()
    {
        return $this->belongsToMany(Unit::class, 'program_unit', 'program_id', 'unit_id')
            ->withPivot(['academic_year_level', 'semester_number', 'is_core'])
            ->withTimestamps();
    }
}
