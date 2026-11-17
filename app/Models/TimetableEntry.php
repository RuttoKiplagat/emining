<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class TimetableEntry extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'teacher_assignment_id', 'room_id', 'day_of_week',
        'start_time', 'end_time', 'type'
    ];

    public function teacherAssignment()
    {
        return $this->belongsTo(TeacherAssignment::class);
    }

    public function room()
    {
        return $this->belongsTo(Room::class);
    }
}
