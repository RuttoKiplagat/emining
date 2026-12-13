<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MpesaTransaction extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'transaction_mode',
        'merchant_request_id',
        'checkout_request_id',
        'mpesa_receipt_number',
        'idempotency_key',
        'student_profile_id',
        'student_account_id',
        'invoice_id',
        'payment_id',
        'phone_number',
        'payer_name',
        'account_reference',
        'amount',
        'expected_amount',
        'currency',
        'environment',
        'verification_mode',
        'status',
        'reconciliation_status',
        'result_code',
        'result_desc',
        'transaction_time',
        'callback_received_at',
        'verified_at',
        'verified_by',
        'reconciled_at',
        'reconciled_by',
        'initiated_by',
        'resolution_notes',
        'raw_request',
        'raw_callback',
        'raw_query',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'expected_amount' => 'decimal:2',
        'transaction_time' => 'datetime',
        'callback_received_at' => 'datetime',
        'verified_at' => 'datetime',
        'reconciled_at' => 'datetime',
        'raw_request' => 'array',
        'raw_callback' => 'array',
        'raw_query' => 'array',
    ];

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

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function initiator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by');
    }

    public function verifier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }
}
