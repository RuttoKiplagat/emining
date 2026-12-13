<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\EnrollmentStatus;
use App\Models\AttendanceRecord;
use App\Models\AttendanceSession;
use App\Models\Setting;
use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\TimetableEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    public function __construct(protected ?AuditService $auditService = null)
    {
        $this->auditService ??= app(AuditService::class);
    }

    public static function getMinAttendanceThreshold(): float
    {
        try {
            $val = Setting::query()->where('key', 'min_attendance_percentage')->value('value');
            if ($val !== null && is_numeric($val)) {
                return max(0.0, min(100.0, (float) $val));
            }
        } catch (\Throwable) {
        }

        return 75.0;
    }

    public static function classifyAttendanceStanding(float $rate, int $totalSessions, float $threshold): string
    {
        if ($totalSessions === 0) {
            return 'no_sessions';
        }
        if ($rate < $threshold) {
            return 'ineligible';
        }
        if ($rate < min(100.0, $threshold + 5.0)) {
            return 'at_risk';
        }

        return 'eligible';
    }

    public function createSession(array $data, $user): AttendanceSession
    {
        try {
            return DB::transaction(function () use ($data, $user) {
                $assignment = TeacherAssignment::with(['classGroup', 'unit', 'semester'])
                    ->where('id', $data['teacher_assignment_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                // Authorization check: strictly super_admin, attendance.override_lock, or owning teacher (NEVER read-only attendance.view_all!)
                if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                    if (! $user->teacherProfile || (int) $user->teacherProfile->id !== (int) $assignment->teacher_profile_id) {
                        throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to create session for this assignment.']);
                    }
                }

                if (! $assignment->isActive()) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Cannot create attendance sessions for an inactive, completed, or cancelled teaching assignment.']);
                }

                // Optional timetable_entry_id verification
                if (! empty($data['timetable_entry_id'])) {
                    $tt = TimetableEntry::find((int) $data['timetable_entry_id']);
                    if (! $tt || (int) $tt->teacher_assignment_id !== (int) $assignment->id) {
                        throw ValidationException::withMessages(['timetable_entry_id' => 'Selected timetable slot does not match this teaching assignment.']);
                    }
                }

                $startNorm = TimetableService::normalizeTime((string) $data['start_time']);
                $endNorm = TimetableService::normalizeTime((string) $data['end_time']);
                if (TimetableService::timeToMinutes($startNorm) >= TimetableService::timeToMinutes($endNorm)) {
                    throw ValidationException::withMessages(['end_time' => 'End time must be after start time.']);
                }

                $sessionDate = Carbon::parse($data['session_date']);
                if ($sessionDate->isFuture()) {
                    throw ValidationException::withMessages(['session_date' => 'Cannot create sessions for future dates.']);
                }

                // Prevent exact duplicates AND overlapping time windows for the same assignment on the same date
                $sameDaySessions = AttendanceSession::where('teacher_assignment_id', $assignment->id)
                    ->whereDate('session_date', $sessionDate->toDateString())
                    ->lockForUpdate()
                    ->get();

                foreach ($sameDaySessions as $existing) {
                    if (TimetableService::intervalsOverlap($startNorm, $endNorm, (string) $existing->start_time, (string) $existing->end_time)) {
                        throw ValidationException::withMessages([
                            'session_date' => sprintf(
                                'An attendance session already exists or overlaps on %s (%s-%s).',
                                $sessionDate->toDateString(),
                                TimetableService::normalizeTime((string) $existing->start_time),
                                TimetableService::normalizeTime((string) $existing->end_time)
                            ),
                        ]);
                    }
                }

                $createPayload = [
                    'teacher_assignment_id' => $assignment->id,
                    'timetable_entry_id' => ! empty($data['timetable_entry_id']) ? (int) $data['timetable_entry_id'] : null,
                    'session_date' => $sessionDate->toDateString(),
                    'start_time' => $startNorm,
                    'end_time' => $endNorm,
                    'topic' => $data['topic'] ?? null,
                    'created_by' => $user->id,
                    'updated_by' => $user->id,
                ];

                $session = AttendanceSession::create($createPayload);

                $eligibleStudents = $this->resolveEligibleStudents($assignment);

                foreach ($eligibleStudents as $student) {
                    AttendanceRecord::create([
                        'attendance_session_id' => $session->id,
                        'student_profile_id' => $student->id,
                        'status' => 'absent',
                    ]);
                }

                return $session->load(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'session_date' => 'A session already exists for this date and time.',
            ]);
        }
    }

    public function updateSession(AttendanceSession $session, array $data, User $user): AttendanceSession
    {
        return DB::transaction(function () use ($session, $data, $user) {
            $lockedSession = AttendanceSession::with('teacherAssignment')
                ->where('id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            $wasLocked = $lockedSession->isLocked();
            if ($wasLocked && ! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                throw ValidationException::withMessages(['session' => 'Editing window for this session has expired.']);
            }

            $assignment = $lockedSession->teacherAssignment;
            if (! $assignment || ! $assignment->isActive()) {
                if (! $user->isSuperAdmin()) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Historical attendance sessions for inactive, completed, or cancelled assignments cannot be modified.']);
                }
            }

            if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                if (! $user->teacherProfile || ! $assignment || (int) $user->teacherProfile->id !== (int) $assignment->teacher_profile_id) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to modify this session.']);
                }
            }

            $newDate = isset($data['session_date']) ? Carbon::parse($data['session_date']) : $lockedSession->session_date->copy();
            if ($newDate->isFuture()) {
                throw ValidationException::withMessages(['session_date' => 'Cannot move session to a future date.']);
            }

            $newStart = isset($data['start_time']) ? TimetableService::normalizeTime((string) $data['start_time']) : TimetableService::normalizeTime((string) $lockedSession->start_time);
            $newEnd = isset($data['end_time']) ? TimetableService::normalizeTime((string) $data['end_time']) : TimetableService::normalizeTime((string) $lockedSession->end_time);

            if (TimetableService::timeToMinutes($newStart) >= TimetableService::timeToMinutes($newEnd)) {
                throw ValidationException::withMessages(['end_time' => 'End time must be after start time.']);
            }

            $sameDay = AttendanceSession::where('teacher_assignment_id', $lockedSession->teacher_assignment_id)
                ->where('id', '!=', $lockedSession->id)
                ->whereDate('session_date', $newDate->toDateString())
                ->lockForUpdate()
                ->get();

            foreach ($sameDay as $other) {
                if (TimetableService::intervalsOverlap($newStart, $newEnd, (string) $other->start_time, (string) $other->end_time)) {
                    throw ValidationException::withMessages([
                        'session_date' => sprintf(
                            'Updated time overlaps an existing session on %s (%s-%s).',
                            $newDate->toDateString(),
                            TimetableService::normalizeTime((string) $other->start_time),
                            TimetableService::normalizeTime((string) $other->end_time)
                        ),
                    ]);
                }
            }

            $old = [
                'session_date' => $lockedSession->session_date->format('Y-m-d'),
                'start_time' => $lockedSession->start_time,
                'end_time' => $lockedSession->end_time,
                'topic' => $lockedSession->topic,
            ];

            $lockedSession->update([
                'session_date' => $newDate->toDateString(),
                'start_time' => $newStart,
                'end_time' => $newEnd,
                'topic' => array_key_exists('topic', $data) ? $data['topic'] : $lockedSession->topic,
                'updated_by' => $user->id,
            ]);

            $this->auditService->log(
                'attendance_session_updated',
                $lockedSession,
                $old,
                [
                    'session_date' => $newDate->toDateString(),
                    'start_time' => $newStart,
                    'end_time' => $newEnd,
                    'topic' => $lockedSession->topic,
                ],
                sprintf('Updated attendance session #%d metadata', $lockedSession->id)
            );

            return $lockedSession->fresh(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']);
        });
    }

    /**
     * Synchronize newly registered eligible students into an unlocked attendance session (additive, never removes marked records).
     *
     * @return array{session: AttendanceSession, added_count: int}
     */
    public function syncRoster(AttendanceSession $session, User $user): array
    {
        return DB::transaction(function () use ($session, $user) {
            $lockedSession = AttendanceSession::with('teacherAssignment')
                ->where('id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedSession->isLocked() && ! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                throw ValidationException::withMessages(['session' => 'Cannot sync roster on a locked attendance session.']);
            }

            $assignment = $lockedSession->teacherAssignment;
            if (! $assignment || ! $assignment->isActive()) {
                throw ValidationException::withMessages(['teacher_assignment_id' => 'Cannot sync roster for an inactive teaching assignment.']);
            }

            if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                if (! $user->teacherProfile || (int) $user->teacherProfile->id !== (int) $assignment->teacher_profile_id) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to sync roster for this session.']);
                }
            }

            $existingStudentIds = AttendanceRecord::where('attendance_session_id', $lockedSession->id)
                ->pluck('student_profile_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $eligibleStudents = $this->resolveEligibleStudents($assignment);
            $added = 0;

            foreach ($eligibleStudents as $student) {
                if (! in_array((int) $student->id, $existingStudentIds, true)) {
                    AttendanceRecord::create([
                        'attendance_session_id' => $lockedSession->id,
                        'student_profile_id' => $student->id,
                        'status' => 'absent',
                    ]);
                    $added++;
                }
            }

            if ($added > 0) {
                $this->auditService->log(
                    'attendance_roster_synced',
                    $lockedSession,
                    null,
                    ['added_students_count' => $added],
                    sprintf('Synchronized %d newly eligible student(s) into attendance session #%d', $added, $lockedSession->id)
                );
            }

            return [
                'session' => $lockedSession->fresh(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']),
                'added_count' => $added,
            ];
        });
    }

    public function lockSession(AttendanceSession $session, User $user): AttendanceSession
    {
        return DB::transaction(function () use ($session, $user) {
            $lockedSession = AttendanceSession::where('id', $session->id)->lockForUpdate()->firstOrFail();

            $lockedSession->update([
                'is_locked' => true,
                'locked_at' => now(),
                'locked_by' => $user->id,
                'updated_by' => $user->id,
            ]);

            $this->auditService->log(
                'attendance_session_locked',
                $lockedSession,
                ['is_locked' => false],
                ['is_locked' => true],
                sprintf('Manually locked attendance session #%d', $lockedSession->id)
            );

            return $lockedSession->fresh(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']);
        });
    }

    public function unlockSession(AttendanceSession $session, User $user, string $reason): AttendanceSession
    {
        $cleanReason = trim($reason);
        if (mb_strlen($cleanReason) < 5) {
            throw ValidationException::withMessages(['reason' => 'A justification reason of at least 5 characters is required to unlock an attendance session.']);
        }

        return DB::transaction(function () use ($session, $user, $cleanReason) {
            $lockedSession = AttendanceSession::where('id', $session->id)->lockForUpdate()->firstOrFail();

            $lockedSession->update([
                'is_locked' => false,
                'unlocked_at' => now(),
                'unlocked_by' => $user->id,
                'lock_override_reason' => mb_substr($cleanReason, 0, 500),
                'updated_by' => $user->id,
            ]);

            $this->auditService->log(
                'attendance_session_unlocked',
                $lockedSession,
                ['is_locked' => true],
                ['is_locked' => false, 'reason' => $cleanReason],
                sprintf('Unlocked attendance session #%d: %s', $lockedSession->id, $cleanReason)
            );

            return $lockedSession->fresh(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']);
        });
    }

    public function updateBulkRecords(AttendanceSession $session, array $recordsData, $user, ?string $overrideReason = null)
    {
        return DB::transaction(function () use ($session, $recordsData, $user, $overrideReason) {
            $lockedSession = AttendanceSession::with('teacherAssignment')
                ->where('id', $session->id)
                ->lockForUpdate()
                ->firstOrFail();

            $wasLocked = $lockedSession->isLocked();

            // Lock enforcement
            if ($wasLocked) {
                if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                    throw ValidationException::withMessages(['session' => 'Editing window for this session has expired.']);
                }
            }

            // Auth & assignment lifecycle check
            $assignment = $lockedSession->teacherAssignment;
            if (! $assignment || ! $assignment->isActive()) {
                if (! $user->isSuperAdmin()) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Historical attendance records for inactive, completed, or cancelled assignments cannot be modified.']);
                }
            }

            // Ownership enforcement: strictly super_admin, attendance.override_lock, or owning teacher (NEVER read-only attendance.view_all!)
            if (! $user->isSuperAdmin() && ! $user->hasPermission('attendance.override_lock')) {
                if (! $user->teacherProfile || ! $assignment || (int) $user->teacherProfile->id !== (int) $assignment->teacher_profile_id || ! $assignment->isActive()) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to modify this session.']);
                }
            }

            // Preload session attendance records in one query under lock
            $requestedStudentIds = collect($recordsData)->pluck('student_profile_id')->unique()->all();
            $existingRecords = AttendanceRecord::where('attendance_session_id', $lockedSession->id)
                ->whereIn('student_profile_id', $requestedStudentIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('student_profile_id');

            $now = now();
            $updatedCount = 0;

            foreach ($recordsData as $recordData) {
                $studentId = $recordData['student_profile_id'];
                $record = $existingRecords->get($studentId);

                if (! $record) {
                    throw ValidationException::withMessages(['student_profile_id' => "Student ID {$studentId} is not in the eligible roster for this session."]);
                }

                $record->update([
                    'status' => $recordData['status'],
                    'remarks' => $recordData['remarks'] ?? null,
                    'marked_by' => $record->marked_by ?? $user->id,
                    'marked_at' => $record->marked_at ?? $now,
                    'updated_by' => $user->id,
                ]);
                $updatedCount++;
            }

            if ($wasLocked) {
                $cleanReason = $overrideReason !== null && trim($overrideReason) !== ''
                    ? mb_substr(trim($overrideReason), 0, 500)
                    : 'Authorized lock override';

                $lockedSession->update([
                    'lock_override_reason' => $cleanReason,
                    'updated_by' => $user->id,
                ]);

                $this->auditService->log(
                    'attendance_lock_overridden',
                    $lockedSession,
                    ['was_locked' => true],
                    ['updated_records_count' => $updatedCount, 'override_reason' => $cleanReason],
                    sprintf('Overrode locked attendance session #%d (%d records): %s', $lockedSession->id, $updatedCount, $cleanReason)
                );
            }

            return $lockedSession->fresh(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'teacherAssignment.teacherProfile']);
        });
    }

    /**
     * Resolve active eligible students for a TeacherAssignment.
     *
     * @return Collection<int, StudentProfile>
     */
    protected function resolveEligibleStudents(TeacherAssignment $assignment): Collection
    {
        $classId = $assignment->class_group_id;
        $unitId = $assignment->unit_id;
        $academicYearId = $assignment->academic_year_id;
        $semesterId = $assignment->semester_id;

        return StudentProfile::where('status', 'active')
            ->whereHas('classes', function ($q) use ($classId) {
                $q->where('class_student.class_group_id', $classId)
                    ->where('class_student.status', 'active');
            })
            ->where(function ($q) use ($academicYearId) {
                $q->whereDoesntHave('enrollments', fn ($eq) => $eq->where('academic_year_id', $academicYearId))
                    ->orWhereHas('enrollments', fn ($eq) => $eq->where('academic_year_id', $academicYearId)->where('status', EnrollmentStatus::ACTIVE->value));
            })
            ->whereHas('unitRegistrations', function ($q) use ($academicYearId, $semesterId, $unitId) {
                $q->where('academic_year_id', $academicYearId)
                    ->where('semester_id', $semesterId)
                    ->where('status', 'approved')
                    ->whereHas('items', function ($iq) use ($unitId) {
                        $iq->where('unit_id', $unitId)->where('status', 'enrolled');
                    });
            })
            ->get();
    }

    public function getStudentStats(StudentProfile $student, ?Collection $preloadedRecords = null)
    {
        $records = $preloadedRecords ?? AttendanceRecord::with(['session.teacherAssignment.unit'])
            ->where('student_profile_id', $student->id)
            ->get();

        $threshold = self::getMinAttendanceThreshold();
        $statsByUnit = [];

        foreach ($records as $record) {
            $assignment = $record->session?->teacherAssignment;
            if (! $assignment || ! $assignment->unit_id) {
                continue;
            }
            $unitId = $assignment->unit_id;
            $unit = $assignment->unit;

            if (! isset($statsByUnit[$unitId])) {
                $statsByUnit[$unitId] = [
                    'unit' => $unit,
                    'total' => 0,
                    'present' => 0,
                    'absent' => 0,
                    'late' => 0,
                    'excused' => 0,
                    'denominator' => 0,
                ];
            }

            $statsByUnit[$unitId]['total']++;
            $statsByUnit[$unitId][$record->status]++;

            if ($record->status !== 'excused') {
                $statsByUnit[$unitId]['denominator']++;
            }
        }

        foreach ($statsByUnit as &$stat) {
            $attended = $stat['present'] + $stat['late'];
            $stat['percentage'] = $stat['denominator'] > 0
                ? round(($attended / $stat['denominator']) * 100, 1)
                : ($stat['total'] > 0 ? 100.0 : 0.0);
            $stat['min_threshold'] = $threshold;
            $stat['standing'] = self::classifyAttendanceStanding($stat['percentage'], $stat['total'], $threshold);
        }

        return array_values($statsByUnit);
    }

    /**
     * Per-assignment attendance summary & at-risk student list for Teacher / Admin oversight.
     *
     * @return array<string, mixed>
     */
    public function getAssignmentSummary(TeacherAssignment $assignment): array
    {
        $threshold = self::getMinAttendanceThreshold();

        $rows = DB::table('attendance_records')
            ->join('attendance_sessions', 'attendance_records.attendance_session_id', '=', 'attendance_sessions.id')
            ->join('student_profiles', 'attendance_records.student_profile_id', '=', 'student_profiles.id')
            ->where('attendance_sessions.teacher_assignment_id', $assignment->id)
            ->whereNull('student_profiles.deleted_at')
            ->select(
                'student_profiles.id as student_id',
                'student_profiles.admission_number',
                'student_profiles.first_name',
                'student_profiles.last_name',
                DB::raw('COUNT(attendance_records.id) as total_sessions'),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'present' THEN 1 ELSE 0 END) as present_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'late' THEN 1 ELSE 0 END) as late_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'excused' THEN 1 ELSE 0 END) as excused_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status = 'absent' THEN 1 ELSE 0 END) as absent_count"),
                DB::raw("SUM(CASE WHEN attendance_records.status != 'excused' THEN 1 ELSE 0 END) as sessions_expected"),
                DB::raw("SUM(CASE WHEN attendance_records.status IN ('present', 'late') THEN 1 ELSE 0 END) as sessions_attended")
            )
            ->groupBy('student_profiles.id', 'student_profiles.admission_number', 'student_profiles.first_name', 'student_profiles.last_name')
            ->orderBy('student_profiles.admission_number')
            ->get()
            ->map(function ($r) use ($threshold) {
                $expected = (int) $r->sessions_expected;
                $attended = (int) $r->sessions_attended;
                $total = (int) $r->total_sessions;
                $rate = $expected > 0 ? round(($attended / $expected) * 100, 1) : ($total > 0 ? 100.0 : 0.0);

                return [
                    'student_id' => (int) $r->student_id,
                    'student_profile_id' => (int) $r->student_id,
                    'admission_number' => $r->admission_number,
                    'student_name' => trim($r->first_name.' '.$r->last_name),
                    'total_sessions' => $total,
                    'present' => (int) $r->present_count,
                    'late' => (int) $r->late_count,
                    'excused' => (int) $r->excused_count,
                    'absent' => (int) $r->absent_count,
                    'sessions_expected' => $expected,
                    'sessions_attended' => $attended,
                    'attendance_rate' => $rate,
                    'percentage' => $rate,
                    'standing' => self::classifyAttendanceStanding($rate, $total, $threshold),
                ];
            })
            ->values();

        $totalSessionsCount = AttendanceSession::where('teacher_assignment_id', $assignment->id)->count();
        $belowThresholdCount = $rows->where('standing', 'ineligible')->count();
        $atRiskCount = $rows->where('standing', 'at_risk')->count();
        $avgRate = $rows->isNotEmpty() ? round((float) $rows->avg('attendance_rate'), 1) : 0.0;

        return [
            'teacher_assignment_id' => $assignment->id,
            'min_attendance_percentage' => $threshold,
            'sessions_count' => $totalSessionsCount,
            'total_sessions' => $totalSessionsCount,
            'students_count' => $rows->count(),
            'average_attendance_rate' => $avgRate,
            'below_threshold_count' => $belowThresholdCount,
            'at_risk_count' => $atRiskCount,
            'students' => $rows->all(),
        ];
    }
}
