<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\Auditable;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AttendanceSession extends Model
{
    use Auditable, HasFactory;

    protected $fillable = [
        'teacher_assignment_id',
        'timetable_entry_id',
        'session_date',
        'start_time',
        'end_time',
        'topic',
        'is_locked',
        'locked_at',
        'locked_by',
        'unlocked_at',
        'unlocked_by',
        'lock_override_reason',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'session_date' => 'date',
        'is_locked' => 'boolean',
        'locked_at' => 'datetime',
        'unlocked_at' => 'datetime',
    ];

    public function teacherAssignment(): BelongsTo
    {
        return $this->belongsTo(TeacherAssignment::class)->withTrashed();
    }

    public function timetableEntry(): BelongsTo
    {
        return $this->belongsTo(TimetableEntry::class, 'timetable_entry_id');
    }

    public function records(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function locker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function unlocker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'unlocked_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public static function resolvedEditWindowHours(): int
    {
        $configured = (int) config('attendance.edit_window_hours', 24);
        if ($configured !== 24) {
            return max(0, $configured);
        }

        try {
            $dbVal = Setting::query()->where('key', 'attendance_edit_window_hours')->value('value');
            if ($dbVal !== null && is_numeric($dbVal)) {
                return max(0, (int) $dbVal);
            }
        } catch (\Throwable) {
        }

        return max(0, $configured);
    }

    public function isLocked(): bool
    {
        if ($this->is_locked) {
            return true;
        }

        // Explicitly unlocked by an authorized administrator overrides automatic time-window lock
        if ($this->unlocked_at !== null && ($this->locked_at === null || $this->unlocked_at->greaterThanOrEqualTo($this->locked_at))) {
            return false;
        }

        $editWindowHours = self::resolvedEditWindowHours();
        $endDateTime = Carbon::parse($this->session_date->format('Y-m-d').' '.$this->end_time);

        return now()->greaterThan($endDateTime->addHours($editWindowHours));
    }
}
