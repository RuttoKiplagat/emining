<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StudentAccountStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentAccount extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'student_profile_id',
        'account_number',
        'currency',
        'total_billed',
        'total_paid',
        'balance',
        'credit_balance',
        'status',
        'remarks',
        'last_billed_at',
        'last_paid_at',
        'last_recalculated_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'total_billed' => 'decimal:2',
        'total_paid' => 'decimal:2',
        'balance' => 'decimal:2',
        'credit_balance' => 'decimal:2',
        'status' => StudentAccountStatus::class,
        'last_billed_at' => 'datetime',
        'last_paid_at' => 'datetime',
        'last_recalculated_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'student_profile_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'student_profile_id', 'student_profile_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'student_profile_id', 'student_profile_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $like = '%'.trim($term).'%';

        return $query->where(function (Builder $q) use ($like) {
            $q->where('account_number', 'like', $like)
                ->orWhereHas('student', function (Builder $sq) use ($like) {
                    $sq->where('admission_number', 'like', $like)
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like);
                });
        });
    }
}
