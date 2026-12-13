<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Support\Money;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'invoice_number',
        'student_account_id',
        'student_profile_id',
        'program_id',
        'student_enrollment_id',
        'fee_structure_id',
        'academic_year_id',
        'semester_id',
        'description',
        'issue_date',
        'due_date',
        'subtotal',
        'discount_amount',
        'amount',
        'amount_paid',
        'balance',
        'currency',
        'status',
        'is_additional_charge',
        'adjustment_reason',
        'notes',
        'student_name_snapshot',
        'admission_number_snapshot',
        'program_name_snapshot',
        'academic_year_name_snapshot',
        'semester_name_snapshot',
        'created_by',
        'issued_by',
        'issued_at',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
        'updated_by',
    ];

    protected $casts = [
        'issue_date' => 'date',
        'due_date' => 'date',
        'subtotal' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
        'balance' => 'decimal:2',
        'is_additional_charge' => 'boolean',
        'issued_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    public function studentAccount(): BelongsTo
    {
        return $this->belongsTo(StudentAccount::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'student_profile_id')->withTrashed();
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(StudentEnrollment::class, 'student_enrollment_id');
    }

    public function feeStructure(): BelongsTo
    {
        return $this->belongsTo(FeeStructure::class)->withTrashed();
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }

    public function feeLocks(): HasMany
    {
        return $this->hasMany(InvoiceFeeLock::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function canonicalStatus(): InvoiceStatus
    {
        return InvoiceStatus::normalize((string) $this->status);
    }

    public function outstandingBalance(): string
    {
        if (in_array((string) $this->status, ['cancelled'], true)) {
            return '0.00';
        }

        return Money::maxZero(
            Money::sub($this->amount ?? '0.00', $this->amount_paid ?? '0.00')
        );
    }

    public function isCurrentlyOverdue(): bool
    {
        $canonical = $this->canonicalStatus();
        if (in_array($canonical, [InvoiceStatus::DRAFT, InvoiceStatus::PAID, InvoiceStatus::CANCELLED], true)) {
            return false;
        }

        if (! $this->due_date) {
            return $canonical === InvoiceStatus::OVERDUE;
        }

        return $this->due_date->isBefore(now()->startOfDay())
            && bccomp($this->outstandingBalance(), '0.00', 2) > 0;
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $search = trim($term);

        return $query->where(function (Builder $q) use ($search) {
            $q->where('invoice_number', 'like', "%{$search}%")
                ->orWhere('description', 'like', "%{$search}%")
                ->orWhere('student_name_snapshot', 'like', "%{$search}%")
                ->orWhere('admission_number_snapshot', 'like', "%{$search}%")
                ->orWhereHas('student', function (Builder $sq) use ($search) {
                    $sq->where('admission_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                });
        });
    }

    public function scopeStatusFilter(Builder $query, string $status): Builder
    {
        $enum = InvoiceStatus::tryFrom(strtolower(trim($status)));
        if (! $enum) {
            return $query->where('status', $status);
        }

        return $query->whereIn('status', InvoiceStatus::dbValuesFor($enum));
    }
}
