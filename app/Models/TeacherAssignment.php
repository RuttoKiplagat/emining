<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TeacherAssignmentStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class TeacherAssignment extends Model
{
    use Auditable, HasFactory, SoftDeletes;

    /**
     * Exclude derived uniqueness surrogate key from user-facing audit history.
     *
     * @var array<int, string>
     */
    protected array $auditExclude = [
        'active_slot_key',
    ];

    protected $fillable = [
        'teacher_profile_id',
        'unit_id',
        'class_group_id',
        'academic_year_id',
        'semester_id',
        'status',
        'notes',
        'assigned_by',
        'updated_by',
        'deactivated_at',
        'active_slot_key',
    ];

    protected $attributes = [
        'status' => 'active',
    ];

    protected $casts = [
        'deactivated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            $status = strtolower(trim((string) ($assignment->status ?: TeacherAssignmentStatus::ACTIVE->value)));
            if (! in_array($status, TeacherAssignmentStatus::values(), true)) {
                $status = TeacherAssignmentStatus::ACTIVE->value;
            }
            $assignment->status = $status;

            if ($status === TeacherAssignmentStatus::ACTIVE->value && ! $assignment->trashed()) {
                $assignment->active_slot_key = "{$assignment->unit_id}:{$assignment->class_group_id}:{$assignment->academic_year_id}:{$assignment->semester_id}";
                $assignment->deactivated_at = null;
            } else {
                $assignment->active_slot_key = null;
                $assignment->deactivated_at = $assignment->deactivated_at ?? now();
            }
        });

        static::deleting(function (self $assignment): void {
            if (! $assignment->isForceDeleting()) {
                $assignment->active_slot_key = null;
                $assignment->status = in_array($assignment->status, [
                    TeacherAssignmentStatus::COMPLETED->value,
                    TeacherAssignmentStatus::CANCELLED->value,
                ], true) ? $assignment->status : TeacherAssignmentStatus::INACTIVE->value;
                $assignment->deactivated_at = $assignment->deactivated_at ?? now();
                $assignment->saveQuietly();
            }
        });
    }

    public function statusEnum(): TeacherAssignmentStatus
    {
        return TeacherAssignmentStatus::tryFrom(strtolower(trim((string) $this->status)))
            ?? TeacherAssignmentStatus::ACTIVE;
    }

    public function isActive(): bool
    {
        return $this->statusEnum() === TeacherAssignmentStatus::ACTIVE && ! $this->trashed();
    }

    public function isTerminal(): bool
    {
        return $this->statusEnum()->isTerminal();
    }

    /**
     * @return string[]
     */
    public function allowedTransitions(): array
    {
        return array_map(
            fn (TeacherAssignmentStatus $case) => $case->value,
            $this->statusEnum()->allowedTransitions()
        );
    }

    public function teacherProfile(): BelongsTo
    {
        return $this->belongsTo(TeacherProfile::class);
    }

    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }

    public function classGroup(): BelongsTo
    {
        return $this->belongsTo(ClassGroup::class);
    }

    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'teacher_assignment_id');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class, 'teacher_assignment_id');
    }

    public function timetableEntries(): HasMany
    {
        return $this->hasMany(TimetableEntry::class, 'teacher_assignment_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('teacher_assignments.status', 'active');
    }

    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $normalized = strtolower(trim((string) $status));
        if ($normalized === '' || $normalized === 'all') {
            return $query;
        }

        return $query->where('teacher_assignments.status', $normalized);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $search = trim((string) $term);
        if ($search === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($search) {
            $q->where('teacher_assignments.notes', 'like', "%{$search}%")
                ->orWhereHas('teacherProfile', function (Builder $tq) use ($search) {
                    $tq->where('employee_number', 'like', "%{$search}%")
                        ->orWhere('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                })
                ->orWhereHas('unit', function (Builder $uq) use ($search) {
                    $uq->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                })
                ->orWhereHas('classGroup', function (Builder $cq) use ($search) {
                    $cq->where('code', 'like', "%{$search}%")
                        ->orWhere('name', 'like', "%{$search}%");
                });
        });
    }
}
