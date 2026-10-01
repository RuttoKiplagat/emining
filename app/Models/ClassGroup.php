<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ClassGroup extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $table = 'classes';

    protected $fillable = [
        'name',
        'academic_year_id',
        'semester_id',
        'program_id',
        'intake_id',
        'capacity',
    ];

    public function academicYear() { return $this->belongsTo(AcademicYear::class); }
    public function semester() { return $this->belongsTo(Semester::class); }
    public function program() { return $this->belongsTo(Program::class); }
    public function intake() { return $this->belongsTo(Intake::class); }

    public function students()
    {
        return $this->belongsToMany(StudentProfile::class, 'class_student')
            ->withPivot('status')
            ->withTimestamps();
    }

    public function teacherAssignments()
    {
        return $this->hasMany(TeacherAssignment::class, 'class_group_id');
    }
}