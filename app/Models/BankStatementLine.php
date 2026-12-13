<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementLine extends Model
{
    use HasFactory;

    protected $fillable = [
        'bank_statement_import_id',
        'line_number',
        'row_hash',
        'transaction_date',
        'value_date',
        'bank_reference',
        'narration',
        'payer_name',
        'credit_amount',
        'debit_amount',
        'currency',
        'extracted_reference',
        'reconciliation_status',
        'mismatch_reason',
        'matched_student_profile_id',
        'matched_invoice_id',
        'matched_payment_id',
        'reconciled_by',
        'reconciled_at',
        'resolution_notes',
        'raw_row',
    ];

    protected $casts = [
        'line_number' => 'integer',
        'transaction_date' => 'date',
        'value_date' => 'date',
        'credit_amount' => 'decimal:2',
        'debit_amount' => 'decimal:2',
        'reconciled_at' => 'datetime',
        'raw_row' => 'array',
    ];

    public function statementImport(): BelongsTo
    {
        return $this->belongsTo(BankStatementImport::class, 'bank_statement_import_id');
    }

    public function matchedStudent(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'matched_student_profile_id')->withTrashed();
    }

    public function matchedInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'matched_invoice_id');
    }

    public function matchedPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'matched_payment_id');
    }

    public function reconciler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by');
    }
}
