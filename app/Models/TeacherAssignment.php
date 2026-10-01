<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class TeacherAssignment extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'teacher_profile_id',
        'unit_id',
        'class_group_id',
        'academic_year_id',
        'semester_id',
    ];

    public function teacherProfile() { return $this->belongsTo(TeacherProfile::class); }
    public function unit() { return $this->belongsTo(Unit::class); }
    public function classGroup() { return $this->belongsTo(ClassGroup::class); }
    public function academicYear() { return $this->belongsTo(AcademicYear::class); }
    public function semester() { return $this->belongsTo(Semester::class); }
}