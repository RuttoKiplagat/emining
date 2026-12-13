<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceFeeLock extends Model
{
    protected $fillable = [
        'student_profile_id',
        'fee_structure_id',
        'academic_year_id',
        'period_scope_key',
        'invoice_id',
        'invoice_item_id',
    ];

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function invoiceItem(): BelongsTo
    {
        return $this->belongsTo(InvoiceItem::class);
    }
}
