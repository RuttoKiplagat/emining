<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClassGroup extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $table = 'classes';

    protected $fillable = [
        'code',
        'name',
        'description',
        'academic_year_id',
        'semester_id',
        'program_id',
        'intake_id',
        'capacity',
        'is_active',
    ];

    protected $casts = [
        'capacity' => 'integer',
        'is_active' => 'boolean',
    ];

    // -------------------------------------------------------------------------
    // Relationships
    // -------------------------------------------------------------------------

    public function academicYear()
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester()
    {
        return $this->belongsTo(Semester::class);
    }

    public function program()
    {
        return $this->belongsTo(Program::class);
    }

    public function intake()
    {
        return $this->belongsTo(Intake::class);
    }

    public function students()
    {
        return $this->belongsToMany(StudentProfile::class, 'class_student', 'class_group_id', 'student_profile_id')
            ->withPivot('status')
            ->withTimestamps();
    }

    public function activeStudents()
    {
        return $this->belongsToMany(StudentProfile::class, 'class_student', 'class_group_id', 'student_profile_id')
            ->withPivot('status')
            ->wherePivot('status', 'active')
            ->withTimestamps();
    }

    public function historicalStudents()
    {
        return $this->belongsToMany(StudentProfile::class, 'class_student', 'class_group_id', 'student_profile_id')
            ->withPivot('status')
            ->wherePivotIn('status', ['dropped', 'transferred'])
            ->withTimestamps();
    }

    public function teacherAssignments()
    {
        return $this->hasMany(TeacherAssignment::class, 'class_group_id');
    }

    public function activeTeacherAssignments()
    {
        return $this->hasMany(TeacherAssignment::class, 'class_group_id')
            ->where('status', 'active');
    }

    // -------------------------------------------------------------------------
    // Query Scopes
    // -------------------------------------------------------------------------

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('classes.is_active', true);
    }

    public function scopeInactive(Builder $query): Builder
    {
        return $query->where('classes.is_active', false);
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

    public function scopeForProgram(Builder $query, int $programId): Builder
    {
        return $query->where('classes.program_id', $programId);
    }

    public function scopeForAcademicYear(Builder $query, int $academicYearId): Builder
    {
        return $query->where('classes.academic_year_id', $academicYearId);
    }

    public function scopeForSemester(Builder $query, int $semesterId): Builder
    {
        return $query->where('classes.semester_id', $semesterId);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $search = trim((string) $term);
        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('classes.name', 'like', "%{$search}%")
                ->orWhere('classes.code', 'like', "%{$search}%")
                ->orWhere('classes.description', 'like', "%{$search}%")
                ->orWhereHas('program', function (Builder $pq) use ($search) {
                    $pq->where('programs.name', 'like', "%{$search}%")
                        ->orWhere('programs.code', 'like', "%{$search}%");
                })
                ->orWhereHas('academicYear', function (Builder $ayq) use ($search) {
                    $ayq->where('academic_years.name', 'like', "%{$search}%")
                        ->orWhere('academic_years.code', 'like', "%{$search}%");
                });
        });
    }
}
