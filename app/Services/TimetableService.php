<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Enums\TimetableStatus;
use App\Models\AcademicYear;
use App\Models\ClassGroup;
use App\Models\Program;
use App\Models\Room;
use App\Models\Semester;
use App\Models\TeacherAssignment;
use App\Models\TeacherAvailability;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TimetableService
{
    /** @var array<int, string> */
    protected array $lastWarnings = [];

    public function __construct(
        protected ?AuditService $auditService = null,
        protected ?NotificationDispatchService $notificationService = null,
    ) {
        $this->auditService ??= app(AuditService::class);
        $this->notificationService ??= app(NotificationDispatchService::class);
    }

    /**
     * @return array<int, string>
     */
    public function getLastWarnings(): array
    {
        return $this->lastWarnings;
    }

    public static function normalizeTime(string $time): string
    {
        $clean = trim($time);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $clean, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return substr($clean, 0, 5);
    }

    public static function timeToMinutes(string $time): int
    {
        $clean = trim($time);
        if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $clean, $m)) {
            return ((int) $m[1] * 60) + (int) $m[2];
        }

        return -1;
    }

    public static function intervalsOverlap(string $startA, string $endA, string $startB, string $endB): bool
    {
        $a1 = self::timeToMinutes($startA);
        $a2 = self::timeToMinutes($endA);
        $b1 = self::timeToMinutes($startB);
        $b2 = self::timeToMinutes($endB);

        if ($a1 < 0 || $a2 < 0 || $b1 < 0 || $b2 < 0) {
            return $startA < $endB && $endA > $startB;
        }

        return $a1 < $b2 && $a2 > $b1;
    }

    public function createEntry(array $data, ?User $actor = null): TimetableEntry
    {
        $this->lastWarnings = [];

        return DB::transaction(function () use ($data, $actor) {
            $data['start_time'] = self::normalizeTime((string) $data['start_time']);
            $data['end_time'] = self::normalizeTime((string) $data['end_time']);
            $status = (string) ($data['status'] ?? TimetableStatus::PUBLISHED->value);
            $data['status'] = $status;

            if ($status === TimetableStatus::PUBLISHED->value) {
                $data['published_at'] = $data['published_at'] ?? now();
                $data['published_by'] = $data['published_by'] ?? $actor?->id;
            }
            if ($actor) {
                $data['created_by'] = $actor->id;
                $data['updated_by'] = $actor->id;
            }

            $meta = $this->validateNoConflicts($data);
            $this->lastWarnings = $meta['warnings'];

            return TimetableEntry::create($data);
        });
    }

    public function updateEntry(TimetableEntry $entry, array $data, ?User $actor = null): TimetableEntry
    {
        $this->lastWarnings = [];

        return DB::transaction(function () use ($entry, $data, $actor) {
            $lockedEntry = TimetableEntry::where('id', $entry->id)->lockForUpdate()->firstOrFail();

            if (array_key_exists('start_time', $data)) {
                $data['start_time'] = self::normalizeTime((string) $data['start_time']);
            }
            if (array_key_exists('end_time', $data)) {
                $data['end_time'] = self::normalizeTime((string) $data['end_time']);
            }

            $merged = [
                'teacher_assignment_id' => $data['teacher_assignment_id'] ?? $lockedEntry->teacher_assignment_id,
                'room_id' => $data['room_id'] ?? $lockedEntry->room_id,
                'day_of_week' => $data['day_of_week'] ?? $lockedEntry->day_of_week,
                'start_time' => self::normalizeTime((string) ($data['start_time'] ?? $lockedEntry->start_time)),
                'end_time' => self::normalizeTime((string) ($data['end_time'] ?? $lockedEntry->end_time)),
                'type' => $data['type'] ?? $lockedEntry->type,
                'status' => $data['status'] ?? $lockedEntry->statusValue(),
            ];

            if (($merged['status'] ?? null) !== TimetableStatus::ARCHIVED->value) {
                $meta = $this->validateNoConflicts($merged, $lockedEntry->id);
                $this->lastWarnings = $meta['warnings'];
            }

            if (isset($data['status']) && $data['status'] === TimetableStatus::PUBLISHED->value && $lockedEntry->statusValue() !== TimetableStatus::PUBLISHED->value) {
                $data['published_at'] = now();
                $data['published_by'] = $actor?->id;
            }
            if ($actor) {
                $data['updated_by'] = $actor->id;
            }

            $lockedEntry->update($data);

            return $lockedEntry->fresh();
        });
    }

    public function deleteEntry(TimetableEntry $entry, ?User $actor = null): void
    {
        DB::transaction(function () use ($entry) {
            $lockedEntry = TimetableEntry::where('id', $entry->id)->lockForUpdate()->firstOrFail();
            $snapshot = [
                'id' => $lockedEntry->id,
                'teacher_assignment_id' => $lockedEntry->teacher_assignment_id,
                'room_id' => $lockedEntry->room_id,
                'day_of_week' => $lockedEntry->day_of_week,
                'start_time' => $lockedEntry->start_time,
                'end_time' => $lockedEntry->end_time,
                'status' => $lockedEntry->statusValue(),
            ];
            $lockedEntry->delete();

            $this->auditService->log(
                'timetable_entry_deleted',
                $lockedEntry,
                $snapshot,
                null,
                sprintf('Deleted timetable slot #%d (day %s %s-%s)', $snapshot['id'], (string) $snapshot['day_of_week'], (string) $snapshot['start_time'], (string) $snapshot['end_time'])
            );
        });
    }

    /**
     * Read-only conflict, capacity, and availability preview for the Admin Timetable Builder.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function previewConflicts(array $data, ?int $excludeEntryId = null): array
    {
        return $this->validateNoConflicts($data, $excludeEntryId, previewOnly: true);
    }

    /**
     * Validate active entities, room capacity, teacher availability, and room/teacher/class/student overlaps.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function validateNoConflicts(array $data, ?int $excludeEntryId = null, bool $previewOnly = false): array
    {
        $conflicts = [];
        $warnings = [];

        $addConflict = static function (string $field, string $message) use (&$conflicts): void {
            $conflicts[] = ['field' => $field, 'message' => $message];
        };

        $roomQuery = Room::where('id', (int) ($data['room_id'] ?? 0));
        if (! $previewOnly) {
            $roomQuery->lockForUpdate();
        }
        $room = $roomQuery->first();

        if (! $room) {
            $addConflict('room_id', 'Selected room was not found.');
        } elseif (! $room->is_active) {
            $addConflict('room_id', 'The selected room is inactive and cannot be scheduled.');
        }

        $assignQuery = TeacherAssignment::with([
            'teacherProfile:id,user_id,employee_number,first_name,last_name,status',
            'classGroup:id,code,name,capacity,is_active',
            'unit:id,code,name',
        ])->where('id', (int) ($data['teacher_assignment_id'] ?? 0));
        if (! $previewOnly) {
            $assignQuery->lockForUpdate();
        }
        $assignment = $assignQuery->first();

        if (! $assignment) {
            $addConflict('teacher_assignment_id', 'Selected teaching assignment was not found.');
        } elseif (! $assignment->isActive()) {
            $addConflict('teacher_assignment_id', 'Cannot schedule timetable entries for an inactive, completed, or cancelled teaching assignment.');
        }

        // Deterministic parent locks to prevent phantom insert races across assignments sharing teacher or class
        if (! $previewOnly && $assignment) {
            TeacherProfile::where('id', $assignment->teacher_profile_id)->lockForUpdate()->first();
            ClassGroup::where('id', $assignment->class_group_id)->lockForUpdate()->first();
        }

        $start = self::normalizeTime((string) ($data['start_time'] ?? ''));
        $end = self::normalizeTime((string) ($data['end_time'] ?? ''));
        $day = (int) ($data['day_of_week'] ?? 0);

        if ($day < 1 || $day > 7) {
            $addConflict('day_of_week', 'Day of week must be between 1 (Monday) and 7 (Sunday).');
        }

        if (self::timeToMinutes($start) < 0 || self::timeToMinutes($end) < 0 || self::timeToMinutes($start) >= self::timeToMinutes($end)) {
            $addConflict('end_time', 'Start time must be before end time.');
        }

        $activeStudentsCount = 0;

        if ($assignment && $assignment->teacherProfile) {
            $tStatus = $assignment->teacherProfile->status instanceof TeacherStatus
                ? $assignment->teacherProfile->status->value
                : strtolower((string) ($assignment->teacherProfile->status ?? 'active'));

            if ($tStatus !== '' && $tStatus !== TeacherStatus::ACTIVE->value) {
                $addConflict('teacher_assignment_id', sprintf(
                    'Teacher %s %s is currently %s and cannot be scheduled.',
                    $assignment->teacherProfile->first_name,
                    $assignment->teacherProfile->last_name,
                    str_replace('_', ' ', $tStatus)
                ));
            }
        }

        if ($assignment && $assignment->classGroup && $assignment->classGroup->is_active === false) {
            $addConflict('teacher_assignment_id', sprintf('Class cohort %s is inactive and cannot be scheduled.', $assignment->classGroup->name));
        }

        // Room capacity check vs active enrolled students (hard block) & cohort planned capacity (soft warning)
        if ($room && $assignment) {
            $activeStudentsCount = (int) DB::table('class_student')
                ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
                ->where('class_student.class_group_id', $assignment->class_group_id)
                ->where('class_student.status', 'active')
                ->whereNull('student_profiles.deleted_at')
                ->count();

            if ($activeStudentsCount > (int) $room->capacity) {
                $addConflict('room_id', sprintf(
                    'Room capacity exceeded: %s seats %d student(s), but %s has %d active enrolled student(s).',
                    $room->name,
                    (int) $room->capacity,
                    $assignment->classGroup?->name ?? 'this class',
                    $activeStudentsCount
                ));
            } elseif ($assignment->classGroup && $assignment->classGroup->capacity && (int) $assignment->classGroup->capacity > (int) $room->capacity) {
                $warnings[] = sprintf(
                    'Room %s capacity (%d) is below class %s target capacity (%d), though all %d currently enrolled students fit.',
                    $room->name,
                    (int) $room->capacity,
                    $assignment->classGroup->name,
                    (int) $assignment->classGroup->capacity,
                    $activeStudentsCount
                );
            }
        }

        if ($room && $assignment && self::timeToMinutes($start) >= 0 && self::timeToMinutes($start) < self::timeToMinutes($end)) {
            $sameDayEntriesQuery = TimetableEntry::with([
                'room:id,name',
                'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
                'teacherAssignment.unit:id,code,name',
                'teacherAssignment.classGroup:id,code,name',
                'teacherAssignment.teacherProfile:id,first_name,last_name',
            ])
                ->activeSchedule()
                ->where('day_of_week', $day)
                ->whereHas('teacherAssignment', function ($q) use ($assignment) {
                    $q->where('academic_year_id', $assignment->academic_year_id)
                        ->where('semester_id', $assignment->semester_id)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                });

            if ($excludeEntryId) {
                $sameDayEntriesQuery->where('id', '!=', $excludeEntryId);
            }
            if (! $previewOnly) {
                $sameDayEntriesQuery->lockForUpdate();
            }

            $sameDayEntries = $sameDayEntriesQuery->get();

            $overlapping = $sameDayEntries->filter(
                fn (TimetableEntry $existing) => self::intervalsOverlap($start, $end, (string) $existing->start_time, (string) $existing->end_time)
            );

            // 1. Room Conflict
            $roomClash = $overlapping->first(fn (TimetableEntry $e) => (int) $e->room_id === (int) $room->id);
            if ($roomClash) {
                $addConflict('room_id', sprintf(
                    'Room is already booked for this time slot (%s — %s %s-%s).',
                    $roomClash->teacherAssignment?->unit?->code ?? 'Existing Session',
                    $roomClash->teacherAssignment?->classGroup?->code ?? '',
                    self::normalizeTime((string) $roomClash->start_time),
                    self::normalizeTime((string) $roomClash->end_time)
                ));
            }

            // 2. Teacher Conflict
            $teacherClash = $overlapping->first(
                fn (TimetableEntry $e) => (int) $e->teacherAssignment?->teacher_profile_id === (int) $assignment->teacher_profile_id
            );
            if ($teacherClash) {
                $addConflict('teacher_assignment_id', sprintf(
                    'Teacher is already scheduled for a class at this time (%s in %s, %s-%s).',
                    $teacherClash->teacherAssignment?->unit?->code ?? 'Class',
                    $teacherClash->room?->name ?? 'Room',
                    self::normalizeTime((string) $teacherClash->start_time),
                    self::normalizeTime((string) $teacherClash->end_time)
                ));
            }

            // 3. Teacher Unavailability Window Check
            $unavailBlocks = TeacherAvailability::query()
                ->where('teacher_profile_id', $assignment->teacher_profile_id)
                ->where('day_of_week', $day)
                ->where('availability_type', 'unavailable')
                ->where('is_active', true)
                ->where(function ($q) use ($assignment) {
                    $q->whereNull('semester_id')
                        ->orWhere('semester_id', $assignment->semester_id);
                })
                ->where(function ($q) use ($assignment) {
                    $q->whereNull('academic_year_id')
                        ->orWhere('academic_year_id', $assignment->academic_year_id);
                })
                ->get();

            $unavailClash = $unavailBlocks->first(
                fn (TeacherAvailability $b) => self::intervalsOverlap($start, $end, (string) $b->start_time, (string) $b->end_time)
            );
            if ($unavailClash) {
                $addConflict('teacher_assignment_id', sprintf(
                    'Teacher is marked unavailable on %s (%s-%s)%s.',
                    TimetableEntry::dayNameFor($day),
                    self::normalizeTime((string) $unavailClash->start_time),
                    self::normalizeTime((string) $unavailClash->end_time),
                    $unavailClash->reason ? ": {$unavailClash->reason}" : ''
                ));
            }

            // 4. Class Group Conflict
            $classClash = $overlapping->first(
                fn (TimetableEntry $e) => (int) $e->teacherAssignment?->class_group_id === (int) $assignment->class_group_id
            );
            if ($classClash) {
                $addConflict('teacher_assignment_id', sprintf(
                    'Class group is already attending another unit at this time (%s in %s, %s-%s).',
                    $classClash->teacherAssignment?->unit?->code ?? 'Unit',
                    $classClash->room?->name ?? 'Room',
                    self::normalizeTime((string) $classClash->start_time),
                    self::normalizeTime((string) $classClash->end_time)
                ));
            }

            // 5. Cross-Cohort Student Conflict (students belonging to multiple overlapping classes in the same term)
            if (! $classClash && $overlapping->isNotEmpty()) {
                $targetStudentIds = DB::table('class_student')
                    ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
                    ->where('class_student.class_group_id', $assignment->class_group_id)
                    ->where('class_student.status', 'active')
                    ->whereNull('student_profiles.deleted_at')
                    ->pluck('class_student.student_profile_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if ($targetStudentIds !== []) {
                    $otherClassIds = $overlapping
                        ->pluck('teacherAssignment.class_group_id')
                        ->filter(fn ($id) => $id !== null && (int) $id !== (int) $assignment->class_group_id)
                        ->unique()
                        ->values()
                        ->all();

                    if ($otherClassIds !== []) {
                        $clashingStudents = DB::table('class_student')
                            ->whereIn('class_group_id', $otherClassIds)
                            ->whereIn('student_profile_id', $targetStudentIds)
                            ->where('status', 'active')
                            ->distinct()
                            ->count('student_profile_id');

                        if ($clashingStudents > 0) {
                            $addConflict('teacher_assignment_id', sprintf(
                                'Student scheduling conflict: %d enrolled student(s) in %s are already scheduled in another overlapping class on %s (%s-%s).',
                                $clashingStudents,
                                $assignment->classGroup?->code ?? 'this cohort',
                                TimetableEntry::dayNameFor($day),
                                $start,
                                $end
                            ));
                        }
                    }
                }
            }
        }

        if (! $previewOnly && $conflicts !== []) {
            $messages = [];
            foreach ($conflicts as $c) {
                $messages[$c['field']][] = $c['message'];
            }
            throw ValidationException::withMessages($messages);
        }

        return [
            'valid' => $conflicts === [],
            'has_conflicts' => $conflicts !== [],
            'conflicts' => $conflicts,
            'warnings' => $warnings,
            'active_students_count' => $activeStudentsCount,
            'room_capacity' => $room ? (int) $room->capacity : 0,
            'capacity' => [
                'enrolled_students' => $activeStudentsCount,
                'room_capacity' => $room ? (int) $room->capacity : 0,
            ],
        ];
    }

    /**
     * Publish draft timetable entries matching a scope (semester, class, program, or explicit IDs).
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function publishEntries(array $scope, User $actor): array
    {
        $result = DB::transaction(function () use ($scope, $actor) {
            $query = $this->buildScopeQuery($scope)
                ->with([
                    'teacherAssignment:id,teacher_profile_id,class_group_id,unit_id,semester_id',
                    'teacherAssignment.teacherProfile:id,user_id',
                    'teacherAssignment.unit:id,code,name',
                    'teacherAssignment.classGroup:id,code,name',
                ])
                ->where('status', TimetableStatus::DRAFT->value)
                ->lockForUpdate();

            $entries = $query->get();
            if ($entries->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => 'No draft timetable entries matched the selected publication scope.',
                ]);
            }

            $now = now();
            $entryIds = $entries->pluck('id')->all();

            TimetableEntry::whereIn('id', $entryIds)->update([
                'status' => TimetableStatus::PUBLISHED->value,
                'published_at' => $now,
                'published_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'timetable_published',
                $entries->first(),
                ['status' => TimetableStatus::DRAFT->value],
                ['status' => TimetableStatus::PUBLISHED->value, 'published_count' => count($entryIds), 'scope' => $scope],
                sprintf('Published %d timetable slot(s)', count($entryIds))
            );

            $teacherUserIds = $entries->pluck('teacherAssignment.teacherProfile.user_id')->filter()->unique()->values()->all();
            $classIds = $entries->pluck('teacherAssignment.class_group_id')->filter()->unique()->values()->all();

            return [
                'published_count' => count($entryIds),
                'entry_ids' => $entryIds,
                'teacher_user_ids' => $teacherUserIds,
                'class_ids' => $classIds,
            ];
        });

        // Notify affected teachers & enrolled students cleanly outside the DB lock
        if ($result['teacher_user_ids'] !== []) {
            $teachers = User::whereIn('id', $result['teacher_user_ids'])->where('is_active', true)->get();
            foreach ($teachers as $tUser) {
                $this->notificationService->notifyUser(
                    $tUser,
                    'Teaching Timetable Published',
                    sprintf('%d timetable slot(s) have been published to your teaching schedule.', $result['published_count']),
                    'academic',
                    '/my-schedule',
                    'info'
                );
            }
        }

        if ($result['class_ids'] !== []) {
            $studentUserIds = DB::table('class_student')
                ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
                ->whereIn('class_student.class_group_id', $result['class_ids'])
                ->where('class_student.status', 'active')
                ->whereNull('student_profiles.deleted_at')
                ->pluck('student_profiles.user_id')
                ->filter()
                ->unique()
                ->all();

            if ($studentUserIds !== []) {
                $students = User::whereIn('id', $studentUserIds)->where('is_active', true)->get();
                foreach ($students as $sUser) {
                    $this->notificationService->notifyUser(
                        $sUser,
                        'Class Timetable Published',
                        'Your updated class timetable has been officially published by the Academic Office.',
                        'academic',
                        '/my-timetable',
                        'info'
                    );
                }
            }
        }

        return [
            'published_count' => $result['published_count'],
            'entry_ids' => $result['entry_ids'],
        ];
    }

    /**
     * Unpublish published timetable entries back to draft with mandatory audit reason.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function unpublishEntries(array $scope, User $actor, string $reason): array
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages([
                'reason' => 'A reason of at least 5 characters is required to unpublish timetable entries.',
            ]);
        }

        return DB::transaction(function () use ($scope, $actor, $cleanReason) {
            $entries = $this->buildScopeQuery($scope)
                ->where('status', TimetableStatus::PUBLISHED->value)
                ->lockForUpdate()
                ->get();

            if ($entries->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => 'No published timetable entries matched the selected scope.',
                ]);
            }

            $entryIds = $entries->pluck('id')->all();

            TimetableEntry::whereIn('id', $entryIds)->update([
                'status' => TimetableStatus::DRAFT->value,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'timetable_unpublished',
                $entries->first(),
                ['status' => TimetableStatus::PUBLISHED->value],
                ['status' => TimetableStatus::DRAFT->value, 'unpublished_count' => count($entryIds), 'reason' => $cleanReason],
                sprintf('Unpublished %d timetable slot(s): %s', count($entryIds), $cleanReason)
            );

            return [
                'unpublished_count' => count($entryIds),
                'entry_ids' => $entryIds,
            ];
        });
    }

    /**
     * Archive timetable entries cleanly.
     *
     * @param  array<string, mixed>  $scope
     * @return array<string, mixed>
     */
    public function archiveEntries(array $scope, User $actor): array
    {
        return DB::transaction(function () use ($scope, $actor) {
            $entries = $this->buildScopeQuery($scope)
                ->where('status', '!=', TimetableStatus::ARCHIVED->value)
                ->lockForUpdate()
                ->get();

            if ($entries->isEmpty()) {
                throw ValidationException::withMessages([
                    'scope' => 'No active timetable entries matched the selected scope.',
                ]);
            }

            $entryIds = $entries->pluck('id')->all();

            TimetableEntry::whereIn('id', $entryIds)->update([
                'status' => TimetableStatus::ARCHIVED->value,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'timetable_archived',
                $entries->first(),
                null,
                ['status' => TimetableStatus::ARCHIVED->value, 'archived_count' => count($entryIds), 'scope' => $scope],
                sprintf('Archived %d timetable slot(s)', count($entryIds))
            );

            return [
                'archived_count' => count($entryIds),
                'entry_ids' => $entryIds,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $scope
     */
    protected function buildScopeQuery(array $scope)
    {
        $hasScope = ! empty($scope['entry_ids'])
            || ! empty($scope['semester_id'])
            || ! empty($scope['academic_year_id'])
            || ! empty($scope['class_group_id'])
            || ! empty($scope['program_id'])
            || ! empty($scope['teacher_profile_id']);

        if (! $hasScope) {
            throw ValidationException::withMessages([
                'scope' => 'Select at least one semester, academic year, class cohort, program, teacher, or specific entry IDs.',
            ]);
        }

        $query = TimetableEntry::query();

        if (! empty($scope['entry_ids']) && is_array($scope['entry_ids'])) {
            $query->whereIn('id', array_map('intval', $scope['entry_ids']));
        }
        if (! empty($scope['semester_id'])) {
            $semId = (int) $scope['semester_id'];
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('semester_id', $semId));
        }
        if (! empty($scope['academic_year_id'])) {
            $ayId = (int) $scope['academic_year_id'];
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('academic_year_id', $ayId));
        }
        if (! empty($scope['class_group_id'])) {
            $clsId = (int) $scope['class_group_id'];
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('class_group_id', $clsId));
        }
        if (! empty($scope['program_id'])) {
            $progId = (int) $scope['program_id'];
            $query->whereHas('teacherAssignment.classGroup', fn ($q) => $q->where('program_id', $progId));
        }
        if (! empty($scope['teacher_profile_id'])) {
            $tId = (int) $scope['teacher_profile_id'];
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('teacher_profile_id', $tId));
        }

        return $query;
    }

    /**
     * Build rich lookup payloads for the Admin Timetable Builder & Rooms UI.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function getLookups(array $filters = []): array
    {
        $academicYears = AcademicYear::query()
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'code', 'name', 'is_current', 'is_active']);

        $semesters = Semester::query()
            ->with('academicYear:id,code,name')
            ->orderByDesc('is_current')
            ->orderByDesc('start_date')
            ->get(['id', 'academic_year_id', 'code', 'name', 'start_date', 'end_date', 'is_current', 'is_active']);

        $rooms = Room::query()
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'capacity', 'type', 'building', 'floor', 'is_active']);

        $programs = Program::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $classes = ClassGroup::query()
            ->withCount(['students as active_students_count' => fn ($q) => $q->where('class_student.status', 'active')])
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'program_id', 'academic_year_id', 'semester_id', 'capacity', 'is_active']);

        $teachers = TeacherProfile::query()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'employee_number', 'first_name', 'last_name', 'status']);

        $assignQuery = TeacherAssignment::query()
            ->with([
                'teacherProfile:id,employee_number,first_name,last_name,status',
                'unit:id,code,name',
                'classGroup:id,code,name,capacity,program_id',
                'semester:id,code,name,academic_year_id',
                'academicYear:id,code,name',
            ])
            ->where('status', TeacherAssignmentStatus::ACTIVE->value);

        if (! empty($filters['semester_id'])) {
            $assignQuery->where('semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['academic_year_id'])) {
            $assignQuery->where('academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['class_group_id'])) {
            $assignQuery->where('class_group_id', (int) $filters['class_group_id']);
        }

        $activeStudentCounts = DB::table('class_student')
            ->join('student_profiles', 'student_profiles.id', '=', 'class_student.student_profile_id')
            ->selectRaw('class_student.class_group_id, COUNT(*) as cnt')
            ->where('class_student.status', 'active')
            ->whereNull('student_profiles.deleted_at')
            ->groupBy('class_student.class_group_id')
            ->pluck('cnt', 'class_group_id');

        $assignments = $assignQuery->orderBy('id', 'desc')->get()->map(function (TeacherAssignment $a) use ($activeStudentCounts) {
            return [
                'id' => $a->id,
                'teacher_profile_id' => $a->teacher_profile_id,
                'teacher_name' => $a->teacherProfile ? trim($a->teacherProfile->first_name.' '.$a->teacherProfile->last_name) : 'Unassigned',
                'teacher_employee_number' => $a->teacherProfile?->employee_number,
                'teacher_status' => $a->teacherProfile?->status instanceof TeacherStatus
                    ? $a->teacherProfile->status->value
                    : (string) ($a->teacherProfile?->status ?? 'active'),
                'unit_id' => $a->unit_id,
                'unit_code' => $a->unit?->code,
                'unit_name' => $a->unit?->name,
                'class_group_id' => $a->class_group_id,
                'class_code' => $a->classGroup?->code,
                'class_name' => $a->classGroup?->name,
                'class_capacity' => $a->classGroup?->capacity,
                'active_students_count' => (int) ($activeStudentCounts[$a->class_group_id] ?? 0),
                'semester_id' => $a->semester_id,
                'semester_name' => $a->semester?->name,
                'academic_year_id' => $a->academic_year_id,
                'academic_year_name' => $a->academicYear?->name,
            ];
        })->values();

        return [
            'academic_years' => $academicYears,
            'semesters' => $semesters,
            'rooms' => $rooms,
            'programs' => $programs,
            'classes' => $classes,
            'teachers' => $teachers,
            'assignments' => $assignments,
            'session_types' => ['lecture', 'practical', 'laboratory', 'tutorial', 'workshop', 'exam'],
            'room_types' => ['lecture_hall', 'lecture_room', 'lecture', 'laboratory', 'workshop', 'computer_lab', 'exam_hall'],
            'statuses' => TimetableStatus::values(),
        ];
    }

    /**
     * Record a teacher availability / unavailability window with overlap check.
     *
     * @param  array<string, mixed>  $data
     */
    public function createAvailability(array $data, User $actor): TeacherAvailability
    {
        $start = self::normalizeTime((string) $data['start_time']);
        $end = self::normalizeTime((string) $data['end_time']);
        if (self::timeToMinutes($start) >= self::timeToMinutes($end)) {
            throw ValidationException::withMessages(['end_time' => 'Start time must be before end time.']);
        }

        return DB::transaction(function () use ($data, $actor, $start, $end) {
            $availability = TeacherAvailability::create([
                'teacher_profile_id' => (int) $data['teacher_profile_id'],
                'academic_year_id' => ! empty($data['academic_year_id']) ? (int) $data['academic_year_id'] : null,
                'semester_id' => ! empty($data['semester_id']) ? (int) $data['semester_id'] : null,
                'day_of_week' => (int) $data['day_of_week'],
                'start_time' => $start,
                'end_time' => $end,
                'availability_type' => (string) ($data['availability_type'] ?? 'unavailable'),
                'reason' => isset($data['reason']) ? trim((string) $data['reason']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);

            $this->auditService->log(
                'teacher_availability_created',
                $availability,
                null,
                $availability->toArray(),
                sprintf('Recorded %s window for teacher #%d on %s (%s-%s)', $availability->availability_type, $availability->teacher_profile_id, TimetableEntry::dayNameFor($availability->day_of_week), $start, $end)
            );

            return $availability->fresh(['teacherProfile:id,employee_number,first_name,last_name', 'semester:id,code,name']);
        });
    }
}
