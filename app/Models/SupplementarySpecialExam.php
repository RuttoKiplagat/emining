<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class SupplementarySpecialExam extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'student_unit_result_id',
        'student_profile_id',
        'unit_id',
        'semester_id',
        'exam_period_id',
        'exam_paper_id',
        'exam_type',
        'attempt_number',
        'previous_score',
        'previous_coursework_score',
        'previous_exam_score',
        'previous_grade',
        'previous_grade_point',
        'previous_result_status',
        'new_score',
        'new_exam_score',
        'new_exam_percentage',
        'raw_total_score',
        'new_grade',
        'new_grade_point',
        'new_result_status',
        'capped_grade',
        'approval_status',
        'revision_status',
        'request_reason',
        'requested_by',
        'requested_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
        'rejection_reason',
        'invoice_id',
        'calculated_by',
        'calculated_at',
        'revision_approved_by',
        'revision_approved_at',
        'revision_approval_notes',
        'revision_published_by',
        'revision_published_at',
        'calculation_metadata',
    ];

    protected $casts = [
        'attempt_number' => 'integer',
        'previous_score' => 'decimal:2',
        'previous_coursework_score' => 'decimal:2',
        'previous_exam_score' => 'decimal:2',
        'previous_grade_point' => 'decimal:2',
        'new_score' => 'decimal:2',
        'new_exam_score' => 'decimal:2',
        'new_exam_percentage' => 'decimal:2',
        'raw_total_score' => 'decimal:2',
        'new_grade_point' => 'decimal:2',
        'requested_at' => 'datetime',
        'reviewed_at' => 'datetime',
        'calculated_at' => 'datetime',
        'revision_approved_at' => 'datetime',
        'revision_published_at' => 'datetime',
        'calculation_metadata' => 'array',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(StudentUnitResult::class, 'student_unit_result_id');
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function examPeriod(): BelongsTo
    {
        return $this->belongsTo(ExamPeriod::class);
    }

    public function examPaper(): BelongsTo
    {
        return $this->belongsTo(ExamPaper::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function calculator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }

    public function revisionApprover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revision_approved_by');
    }

    public function revisionPublisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revision_published_by');
    }
}
