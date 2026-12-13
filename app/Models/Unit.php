<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Unit extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'department_id',
        'code',
        'name',
        'description',
        'credit_hours',
        'type',
        'is_active',
    ];

    protected $casts = [
        'credit_hours' => 'integer',
        'is_active' => 'boolean',
    ];

    // -------------------------------------------------------------------------
    // Relationships
    // -------------------------------------------------------------------------

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function programs()
    {
        return $this->belongsToMany(Program::class, 'program_unit', 'unit_id', 'program_id')
            ->withPivot(['academic_year_level', 'semester_number', 'is_core'])
            ->withTimestamps();
    }

    public function prerequisites()
    {
        return $this->belongsToMany(Unit::class, 'unit_prerequisites', 'unit_id', 'prerequisite_unit_id');
    }

    public function dependentUnits()
    {
        return $this->belongsToMany(Unit::class, 'unit_prerequisites', 'prerequisite_unit_id', 'unit_id');
    }

    public function teacherAssignments()
    {
        return $this->hasMany(TeacherAssignment::class);
    }

    public function registrationItems()
    {
        return $this->hasMany(UnitRegistrationItem::class);
    }

    public function examPapers()
    {
        return $this->hasMany(ExamPaper::class);
    }

    public function studentUnitResults()
    {
        return $this->hasMany(StudentUnitResult::class);
    }

    public function supplementarySpecialExams()
    {
        return $this->hasMany(SupplementarySpecialExam::class);
    }

    // -------------------------------------------------------------------------
    // Query Scopes
    // -------------------------------------------------------------------------

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('units.is_active', true);
    }

    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('units.is_active', false);
    }

    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $normalized = strtolower(trim((string) $status));
        if ($normalized === 'active') {
            return $query->active();
        }
        if ($normalized === 'inactive') {
            return $query->inactive();
        }

        return $query;
    }

    public function scopeForDepartment(Builder $query, int $departmentId): Builder
    {
        return $query->where('units.department_id', $departmentId);
    }

    public function scopeForProgram(Builder $query, int $programId): Builder
    {
        return $query->whereHas('programs', function (Builder $q) use ($programId) {
            $q->where('programs.id', $programId);
        });
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $search = trim((string) $term);
        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('units.name', 'like', "%{$search}%")
                ->orWhere('units.code', 'like', "%{$search}%")
                ->orWhere('units.type', 'like', "%{$search}%")
                ->orWhere('units.description', 'like', "%{$search}%")
                ->orWhereHas('department', function (Builder $dq) use ($search) {
                    $dq->where('departments.name', 'like', "%{$search}%")
                        ->orWhere('departments.code', 'like', "%{$search}%");
                })
                ->orWhereHas('programs', function (Builder $pq) use ($search) {
                    $pq->where('programs.name', 'like', "%{$search}%")
                        ->orWhere('programs.code', 'like', "%{$search}%");
                });
        });
    }
}
