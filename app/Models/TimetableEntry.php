<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TimetableStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TimetableEntry extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'teacher_assignment_id',
        'room_id',
        'day_of_week',
        'start_time',
        'end_time',
        'type',
        'status',
        'published_at',
        'published_by',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'published_at' => 'datetime',
    ];

    public function teacherAssignment(): BelongsTo
    {
        return $this->belongsTo(TeacherAssignment::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function publisher(): BelongsTo
    {
        return $this->belongsTo(User::class, 'published_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function attendanceSessions(): HasMany
    {
        return $this->hasMany(AttendanceSession::class, 'timetable_entry_id');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('status', TimetableStatus::PUBLISHED->value)
                ->orWhereNull('status');
        });
    }

    public function scopeActiveSchedule(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where('status', '!=', TimetableStatus::ARCHIVED->value)
                ->orWhereNull('status');
        });
    }

    public function statusValue(): string
    {
        return $this->status ?: TimetableStatus::PUBLISHED->value;
    }

    public static function dayNameFor(int|string|null $day): string
    {
        $map = [
            1 => 'Monday',
            2 => 'Tuesday',
            3 => 'Wednesday',
            4 => 'Thursday',
            5 => 'Friday',
            6 => 'Saturday',
            7 => 'Sunday',
        ];

        if (is_numeric($day)) {
            return $map[(int) $day] ?? (string) $day;
        }

        return (string) ($day ?? '');
    }
}
