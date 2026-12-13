<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EnrollmentStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class StudentEnrollment extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    protected $fillable = [
        'student_profile_id',
        'program_id',
        'class_group_id',
        'academic_year_id',
        'semester_id',
        'intake_id',
        'status',
        'enrollment_date',
        'remarks',
        'enrolled_by',
        'updated_by',
        'active_enrollment_key',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected $casts = [
        'status' => EnrollmentStatus::class,
        'enrollment_date' => 'date',
    ];

    /**
     * Exclude internal composite uniqueness key from human-readable audit log diffs.
     *
     * @var string[]
     */
    protected array $auditExclude = [
        'active_enrollment_key',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $enrollment): void {
            $statusValue = $enrollment->status instanceof EnrollmentStatus
                ? $enrollment->status->value
                : strtolower(trim((string) ($enrollment->status ?: 'active')));

            $enum = EnrollmentStatus::tryFrom($statusValue) ?? EnrollmentStatus::ACTIVE;
            $enrollment->status = $enum;

            if ($enum->isBlockingDuplicate() && ! $enrollment->trashed()) {
                $enrollment->active_enrollment_key = "{$enrollment->student_profile_id}:{$enrollment->program_id}:{$enrollment->academic_year_id}";
            } else {
                $enrollment->active_enrollment_key = null;
            }
        });

        static::deleting(function (self $enrollment): void {
            if (! $enrollment->isForceDeleting()) {
                $enrollment->active_enrollment_key = null;
                $enrollment->saveQuietly();
            }
        });
    }

    public function studentProfile(): BelongsTo
    {
        return $this->belongsTo(StudentProfile::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class, 'class_group_id');
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function intake(): BelongsTo
    {
        return $this->belongsTo(Intake::class);
    }

    public function enrolledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enrolled_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('student_enrollments.status', EnrollmentStatus::ACTIVE->value);
    }

    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $normalized = strtolower(trim((string) $status));
        if ($normalized === '' || $normalized === 'all') {
            return $query;
        }

        return $query->where('student_enrollments.status', $normalized);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $search = trim((string) $term);
        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('student_enrollments.remarks', 'like', "%{$search}%")
                ->orWhereHas('studentProfile', function (Builder $sq) use ($search) {
                    $sq->where('admission_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                })
                ->orWhereHas('program', function (Builder $pq) use ($search) {
                    $pq->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                })
                ->orWhereHas('classGroup', function (Builder $cq) use ($search) {
                    $cq->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
        });
    }
}
