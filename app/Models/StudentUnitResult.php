<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\ResultApprovalStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentUnitResult extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'student_profile_id',
        'unit_id',
        'semester_id',
        'grading_scheme_id',
        'coursework_score',
        'exam_score',
        'exam_percentage',
        'total_score',
        'grade',
        'grade_point',
        'credit_hours',
        'credit_points',
        'result_status',
        'approval_status',
        'remarks',
        'calculated_by',
        'calculated_at',
        'calculation_metadata',
        'processing_batch_ref',
        'is_published',
        'published_by',
        'published_at',
        'withdrawn_by',
        'withdrawn_at',
        'withdrawal_reason',
        'approved_by',
        'approved_at',
        'approval_notes',
        'rejected_by',
        'rejected_at',
        'rejection_reason',
    ];

    protected $casts = [
        'coursework_score' => 'decimal:2',
        'exam_score' => 'decimal:2',
        'exam_percentage' => 'decimal:2',
        'total_score' => 'decimal:2',
        'grade_point' => 'decimal:2',
        'credit_hours' => 'decimal:2',
        'credit_points' => 'decimal:2',
        'calculated_at' => 'datetime',
        'calculation_metadata' => 'array',
        'is_published' => 'boolean',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'published_at' => 'datetime',
        'withdrawn_at' => 'datetime',
    ];

    public function approvalStatusEnum(): ResultApprovalStatus
    {
        return ResultApprovalStatus::tryFrom((string) $this->approval_status) ?? ResultApprovalStatus::DRAFT;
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

    public function gradingScheme(): BelongsTo
    {
        return $this->belongsTo(GradingScheme::class, 'grading_scheme_id');
    }

    public function calculator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'calculated_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function rejector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rejected_by');
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function withdrawer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'withdrawn_by');
    }

    public function supplementaryExams(): HasMany
    {
        return $this->hasMany(SupplementarySpecialExam::class, 'student_unit_result_id')->orderBy('attempt_number')->orderBy('id');
    }
}
