<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class AdmissionApplication extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = [
        'first_name', 'last_name', 'middle_name', 'email', 'phone', 'dob',
        'gender', 'national_id', 'address', 'program_id', 'intake_id',
        'status', 'application_date', 'reviewed_by', 'review_date', 'remarks',
        'created_student_id'
    ];

    protected $casts = [
        'dob' => 'date',
        'application_date' => 'datetime',
        'review_date' => 'datetime',
    ];

    public function program() { return $this->belongsTo(Program::class); }
    public function intake() { return $this->belongsTo(Intake::class); }
    public function reviewer() { return $this->belongsTo(User::class, 'reviewed_by'); }
    public function student() { return $this->belongsTo(StudentProfile::class, 'created_student_id'); }
}
