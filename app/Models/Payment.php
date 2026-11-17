<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Traits\Auditable;

class Payment extends Model
{
    use SoftDeletes, HasFactory, Auditable;

    protected $fillable = [
        'student_profile_id', 'invoice_id', 'amount', 'payment_method',
        'reference_number', 'payment_date', 'status', 'processed_by', 'remarks'
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'payment_date' => 'datetime',
    ];

    public function student() { return $this->belongsTo(StudentProfile::class, 'student_profile_id'); }
    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function processor() { return $this->belongsTo(User::class, 'processed_by'); }
}