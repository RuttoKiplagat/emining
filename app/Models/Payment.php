<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use LogicException;

class Payment extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'receipt_number',
        'student_account_id',
        'student_profile_id',
        'invoice_id',
        'amount',
        'currency',
        'allocated_amount',
        'unallocated_amount',
        'payment_method',
        'provider',
        'reference_number',
        'external_reference',
        'payer_phone',
        'payer_name',
        'idempotency_key',
        'payment_date',
        'recorded_at',
        'status',
        'verification_status',
        'verified_at',
        'verified_by',
        'reconciled_at',
        'reconciled_by',
        'description',
        'processed_by',
        'created_by',
        'updated_by',
        'remarks',
        'provider_metadata',
        'student_name_snapshot',
        'admission_number_snapshot',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'allocated_amount' => 'decimal:2',
        'unallocated_amount' => 'decimal:2',
        'payment_date' => 'datetime',
        'recorded_at' => 'datetime',
        'verified_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'provider_metadata' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $payment): void {
            if ($payment->getOriginal('status') !== PaymentStatus::COMPLETED->value) {
                return;
            }

            if ($payment->isDirty('amount') && bccomp((string) $payment->getOriginal('amount'), (string) $payment->amount, 2) !== 0) {
                throw new LogicException('Confirmed payment amount is immutable and cannot be modified.');
            }

            foreach ([
                'currency',
                'student_profile_id',
                'student_account_id',
                'receipt_number',
                'reference_number',
                'external_reference',
                'payment_method',
                'status',
            ] as $field) {
                if ($payment->getOriginal($field) !== null && $payment->isDirty($field)) {
                    throw new LogicException("Confirmed payment attribute '{$field}' is immutable and cannot be modified.");
                }
            }

            if ($payment->getOriginal('payment_date') !== null && $payment->isDirty('payment_date')) {
                $origDate = (string) $payment->getOriginal('payment_date');
                $newDate = $payment->payment_date?->format('Y-m-d H:i:s') ?? '';
                if ($origDate !== $newDate && substr($origDate, 0, 10) !== substr($newDate, 0, 10)) {
                    throw new LogicException('Confirmed payment date is immutable and cannot be modified.');
                }
            }
        });

        static::deleting(function (self $payment): void {
            if ($payment->getOriginal('status') === PaymentStatus::COMPLETED->value || $payment->isForceDeleting()) {
                throw new LogicException('Confirmed payments are permanent financial records and cannot be deleted.');
            }
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'student_profile_id')->withTrashed();
    }

    public function studentAccount(): BelongsTo
    {
        return $this->belongsTo(StudentAccount::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
    }

    public function processor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }

    public function mpesaTransactions(): HasMany
    {
        return $this->hasMany(MpesaTransaction::class);
    }

    public function methodLabel(): string
    {
        return PaymentMethod::tryFrom((string) $this->payment_method)?->label()
            ?? ucfirst(str_replace('_', ' ', (string) $this->payment_method));
    }

    public function statusLabel(): string
    {
        return PaymentStatus::tryFrom((string) $this->status)?->label()
            ?? ucfirst((string) $this->status);
    }

    public function scopeSearch(Builder $query, string $term): Builder
    {
        $clean = trim($term);
        if ($clean === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($clean) {
            $q->where('receipt_number', 'like', "%{$clean}%")
                ->orWhere('reference_number', 'like', "%{$clean}%")
                ->orWhere('external_reference', 'like', "%{$clean}%")
                ->orWhere('student_name_snapshot', 'like', "%{$clean}%")
                ->orWhere('admission_number_snapshot', 'like', "%{$clean}%")
                ->orWhereHas('student', function (Builder $sq) use ($clean) {
                    $sq->where('admission_number', 'like', "%{$clean}%")
                        ->orWhere('first_name', 'like', "%{$clean}%")
                        ->orWhere('last_name', 'like', "%{$clean}%");
                });
        });
    }
}
