<?php

namespace App\Services;

use App\Models\Room;
use App\Models\TimetableEntry;
use App\Models\TeacherAssignment;
use Illuminate\Support\Facades\DB;
use Exception;

class TimetableService
{
    public function createEntry(array $data): TimetableEntry
    {
        return DB::transaction(function () use ($data) {
            $this->validateNoConflicts($data);
            return TimetableEntry::create($data);
        });
    }

    public function updateEntry(TimetableEntry $entry, array $data): TimetableEntry
    {
        return DB::transaction(function () use ($entry, $data) {
            $checkData = array_merge($entry->toArray(), $data);
            $this->validateNoConflicts($checkData, $entry->id);
            
            $entry->update($data);
            return $entry;
        });
    }

    public function deleteEntry(TimetableEntry $entry): void
    {
        $entry->delete();
    }

    protected function validateNoConflicts(array $data, ?int $excludeEntryId = null): void
    {
        $room = Room::findOrFail($data['room_id']);
        if (!$room->is_active) {
            throw new \InvalidArgumentException("The selected room is inactive and cannot be scheduled.");
        }

        $assignment = TeacherAssignment::findOrFail($data['teacher_assignment_id']);

        $day = $data['day_of_week'];
        $start = $data['start_time'];
        $end = $data['end_time'];

        if ($start >= $end) {
            throw new \InvalidArgumentException("Start time must be before end time.");
        }

        // 1. Room Conflict
        $roomConflict = TimetableEntry::where('room_id', $room->id)
            ->where('day_of_week', $day)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start);
        
        if ($excludeEntryId) $roomConflict->where('id', '!=', $excludeEntryId);

        if ($roomConflict->exists()) {
            throw new \InvalidArgumentException("Room is already booked for this time slot.");
        }

        // 2. Teacher Conflict
        $teacherConflict = TimetableEntry::whereHas('teacherAssignment', function ($q) use ($assignment) {
                $q->where('teacher_profile_id', $assignment->teacher_profile_id);
            })
            ->where('day_of_week', $day)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start);

        if ($excludeEntryId) $teacherConflict->where('id', '!=', $excludeEntryId);

        if ($teacherConflict->exists()) {
            throw new \InvalidArgumentException("Teacher is already scheduled for a class at this time.");
        }

        // 3. ClassGroup Conflict
        $classConflict = TimetableEntry::whereHas('teacherAssignment', function ($q) use ($assignment) {
                $q->where('class_group_id', $assignment->class_group_id);
            })
            ->where('day_of_week', $day)
            ->where('start_time', '<', $end)
            ->where('end_time', '>', $start);

        if ($excludeEntryId) $classConflict->where('id', '!=', $excludeEntryId);

        if ($classConflict->exists()) {
            throw new \InvalidArgumentException("Class group is already attending another unit at this time.");
        }
    }
}
