<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BankStatementImport extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'bank_name',
        'account_number',
        'file_name',
        'file_path',
        'file_hash',
        'currency',
        'total_rows',
        'matched_rows',
        'unmatched_rows',
        'duplicate_rows',
        'reconciled_rows',
        'failed_rows',
        'status',
        'imported_by',
        'imported_at',
        'notes',
    ];

    protected $casts = [
        'imported_at' => 'datetime',
        'total_rows' => 'integer',
        'matched_rows' => 'integer',
        'unmatched_rows' => 'integer',
        'duplicate_rows' => 'integer',
        'reconciled_rows' => 'integer',
        'failed_rows' => 'integer',
    ];

    public function lines(): HasMany
    {
        return $this->hasMany(BankStatementLine::class)->orderBy('line_number');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}
