<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentSemesterSummary extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'student_profile_id',
        'semester_id',
        'credits_attempted',
        'credits_earned',
        'quality_points',
        'semester_gpa',
        'cumulative_credits_attempted',
        'cumulative_credits_earned',
        'cumulative_quality_points',
        'cumulative_gpa',
        'academic_standing',
        'is_frozen_transcript',
        'frozen_by',
        'frozen_at',
        'freeze_notes',
        'unfrozen_by',
        'unfrozen_at',
        'unfreeze_reason',
    ];

    protected $casts = [
        'credits_attempted' => 'decimal:2',
        'credits_earned' => 'decimal:2',
        'quality_points' => 'decimal:2',
        'semester_gpa' => 'decimal:2',
        'cumulative_credits_attempted' => 'decimal:2',
        'cumulative_credits_earned' => 'decimal:2',
        'cumulative_quality_points' => 'decimal:2',
        'cumulative_gpa' => 'decimal:2',
        'is_frozen_transcript' => 'boolean',
        'frozen_at' => 'datetime',
        'unfrozen_at' => 'datetime',
    ];

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function freezer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'frozen_by');
    }

    public function unfreezer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unfrozen_by');
    }
}
