<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExamPaperStatus;
use App\Enums\ExamType;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExamPaper extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'reference_number',
        'title',
        'exam_period_id',
        'program_id',
        'unit_id',
        'academic_level',
        'class_group_id',
        'exam_type',
        'exam_date',
        'start_time',
        'end_time',
        'duration_minutes',
        'room_id',
        'venue',
        'invigilator_id',
        'max_score',
        'weight',
        'instructions',
        'status',
        'cancellation_reason',
        'scheduled_by',
        'scheduled_at',
        'approved_by',
        'approved_at',
        'started_at',
        'completed_at',
        'cancelled_by',
        'cancelled_at',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'exam_date' => 'date',
        'duration_minutes' => 'integer',
        'academic_level' => 'integer',
        'max_score' => 'decimal:2',
        'weight' => 'decimal:2',
        'scheduled_at' => 'datetime',
        'approved_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (ExamPaper $paper) {
            if (empty($paper->exam_type)) {
                $paper->exam_type = ExamType::END_OF_SEMESTER->value;
            }
            if (empty($paper->status)) {
                $paper->status = ExamPaperStatus::DRAFT->value;
            }
            if (empty($paper->reference_number)) {
                $year = $paper->exam_date ? substr((string) $paper->exam_date, 0, 4) : date('Y');
                $nextId = (int) (static::withTrashed()->max('id') ?? 0) + 1;
                $paper->reference_number = sprintf('EXM-%s-%06d', $year, $nextId);
            }
        });
    }

    public function statusEnum(): ExamPaperStatus
    {
        if ($this->status instanceof ExamPaperStatus) {
            return $this->status;
        }

        return ExamPaperStatus::tryFrom((string) $this->status) ?? ExamPaperStatus::DRAFT;
    }

    public function typeEnum(): ExamType
    {
        if ($this->exam_type instanceof ExamType) {
            return $this->exam_type;
        }

        return ExamType::tryFrom((string) $this->exam_type) ?? ExamType::END_OF_SEMESTER;
    }

    public function examPeriod(): BelongsTo
    {
        return $this->belongsTo(ExamPeriod::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class, 'class_group_id');
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function invigilator(): BelongsTo
    {
        return $this->belongsTo(TeacherProfile::class, 'invigilator_id');
    }

    public function marks(): HasMany
    {
        return $this->hasMany(ExamMark::class);
    }

    public function scheduler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scheduled_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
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
