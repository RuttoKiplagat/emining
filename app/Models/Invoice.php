<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class Invoice extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = [
        'student_profile_id', 'fee_structure_id', 'academic_year_id', 'semester_id',
        'description', 'amount', 'amount_paid', 'due_date', 'status'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'due_date' => 'date',
    ];

    public function student() { return $this->belongsTo(StudentProfile::class, 'student_profile_id'); }
    public function feeStructure() { return $this->belongsTo(FeeStructure::class); }
    public function semester() { return $this->belongsTo(Semester::class); }
    public function payments() { return $this->hasMany(Payment::class); }
}