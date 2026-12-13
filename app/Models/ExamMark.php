<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ExamMarkStatus;
use App\Enums\ExamPaperStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ExamMark extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'exam_paper_id',
        'student_profile_id',
        'score',
        'max_score',
        'is_absent',
        'irregularity_reported',
        'entry_status',
        'remarks',
        'entered_by',
        'updated_by',
        'submitted_by',
        'submitted_at',
        'locked_by',
        'locked_at',
        'override_reason',
    ];

    protected $attributes = [
        'is_absent' => false,
        'irregularity_reported' => false,
    ];

    protected $casts = [
        'score' => 'decimal:2',
        'max_score' => 'decimal:2',
        'is_absent' => 'boolean',
        'irregularity_reported' => 'boolean',
        'entry_status' => ExamMarkStatus::class,
        'submitted_at' => 'datetime',
        'locked_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (ExamMark $mark) {
            if (empty($mark->entry_status)) {
                $paper = $mark->relationLoaded('examPaper')
                    ? $mark->examPaper
                    : ($mark->exam_paper_id ? ExamPaper::find($mark->exam_paper_id) : null);

                $isLegacyLockedFixture = $paper
                    && $paper->statusEnum() === ExamPaperStatus::LOCKED
                    && $mark->entered_by === null
                    && $mark->submitted_by === null;

                $mark->entry_status = $isLegacyLockedFixture
                    ? ExamMarkStatus::LOCKED->value
                    : ExamMarkStatus::DRAFT->value;
            }
        });
    }

    public function statusEnum(): ExamMarkStatus
    {
        if ($this->entry_status instanceof ExamMarkStatus) {
            return $this->entry_status;
        }

        return ExamMarkStatus::tryFrom((string) $this->entry_status) ?? ExamMarkStatus::DRAFT;
    }

    public function examPaper(): BelongsTo
    {
        return $this->belongsTo(ExamPaper::class);
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class, 'student_profile_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function lockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }
}
