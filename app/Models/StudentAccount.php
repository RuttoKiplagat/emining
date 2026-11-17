<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class StudentAccount extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'student_profile_id', 'total_billed', 'total_paid', 'balance'
    ];

    protected $casts = [
        'total_billed' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'balance' => 'decimal:2',
    ];

    public function student() { return $this->belongsTo(StudentProfile::class, 'student_profile_id'); }
}