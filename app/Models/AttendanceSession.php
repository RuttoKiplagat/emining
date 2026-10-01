<?php

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AttendanceSession extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'teacher_assignment_id',
        'session_date',
        'start_time',
        'end_time',
        'topic'
    ];

    protected $casts = [
        'session_date' => 'date',
    ];

    public function teacherAssignment()
    {
        return $this->belongsTo(TeacherAssignment::class);
    }

    public function records()
    {
        return $this->hasMany(AttendanceRecord::class);
    }
    
    public function isLocked()
    {
        $editWindowHours = config('attendance.edit_window_hours', 24);
        $endDateTime = \Carbon\Carbon::parse($this->session_date->format('Y-m-d') . ' ' . $this->end_time);
        
        return now()->greaterThan($endDateTime->addHours($editWindowHours));
    }
}