<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Department extends Model
{
    use HasFactory, SoftDeletes, Auditable;

    protected $fillable = [
        'code',
        'name',
        'description',
        'head_of_department_id',
        'is_active',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function headOfDepartment()
    {
        return $this->belongsTo(User::class, 'head_of_department_id');
    }

    public function programs()
    {
        return $this->hasMany(Program::class);
    }

    public function units()
    {
        return $this->hasMany(Unit::class);
    }

    public function teachers()
    {
        return $this->belongsToMany(TeacherProfile::class, 'department_teacher', 'department_id', 'teacher_id')
            ->withTimestamps();
    }
}
