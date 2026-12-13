<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExamPeriodStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExamPeriod extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'code',
        'name',
        'description',
        'academic_year_id',
        'semester_id',
        'start_date',
        'end_date',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (ExamPeriod $period) {
            if (empty($period->status)) {
                $period->status = ExamPeriodStatus::DRAFT->value;
            }
            if (empty($period->code)) {
                $year = $period->start_date ? substr((string) $period->start_date, 0, 4) : date('Y');
                $nextId = (int) (static::withTrashed()->max('id') ?? 0) + 1;
                $period->code = sprintf('EXMP-%s-%04d', $year, $nextId);
            }
        });
    }

    public function statusEnum(): ExamPeriodStatus
    {
        return ExamPeriodStatus::tryFrom((string) $this->status) ?? ExamPeriodStatus::DRAFT;
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function papers(): HasMany
    {
        return $this->hasMany(ExamPaper::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
