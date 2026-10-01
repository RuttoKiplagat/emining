<?php

namespace App\Services;

use App\Models\AttendanceSession;
use App\Models\AttendanceRecord;
use App\Models\TeacherAssignment;
use App\Models\StudentProfile;
use App\Models\UnitRegistrationItem;
use App\Models\ClassGroup;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;

class AttendanceService
{
    public function createSession(array $data, $user): AttendanceSession
    {
        return DB::transaction(function () use ($data, $user) {
            $assignment = TeacherAssignment::with(['classGroup', 'unit'])->findOrFail($data['teacher_assignment_id']);
            
            // Authorization check
            if (!$user->hasPermission('attendance.override_lock') && !$user->hasPermission('attendance.view_all')) {
                if (!$user->teacherProfile || $user->teacherProfile->id !== $assignment->teacher_profile_id) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to create session for this assignment.']);
                }
            }

            // Validate date/time
            $startTime = Carbon::parse($data['start_time']);
            $endTime = Carbon::parse($data['end_time']);
            if ($endTime->lessThanOrEqualTo($startTime)) {
                throw ValidationException::withMessages(['end_time' => 'End time must be after start time.']);
            }

            $sessionDate = Carbon::parse($data['session_date']);
            if ($sessionDate->isFuture()) {
                throw ValidationException::withMessages(['session_date' => 'Cannot create sessions for future dates.']);
            }

            // Duplicate check
            $exists = AttendanceSession::where('teacher_assignment_id', $assignment->id)
                ->where('session_date', $data['session_date'])
                ->where('start_time', $data['start_time'])
                ->exists();
            if ($exists) {
                throw ValidationException::withMessages(['session_date' => 'A session already exists for this date and time.']);
            }

            $session = AttendanceSession::create($data);

            // Fetch eligible students
            // Rule: Active student + Active class membership + Approved Unit Registration + same term
            $classId = $assignment->class_group_id;
            $unitId = $assignment->unit_id;
            $academicYearId = $assignment->academic_year_id;
            $semesterId = $assignment->semester_id;

            $eligibleStudents = StudentProfile::where('status', 'active')
                ->whereHas('classes', function($q) use ($classId) {
                    $q->where('class_group_id', $classId)->where('status', 'active');
                })
                ->whereHas('unitRegistrations', function($q) use ($academicYearId, $semesterId, $unitId) {
                    $q->where('academic_year_id', $academicYearId)
                      ->where('semester_id', $semesterId)
                      ->where('status', 'approved')
                      ->whereHas('items', function($iq) use ($unitId) {
                          $iq->where('unit_id', $unitId)->where('status', 'enrolled');
                      });
                })->get();

            // Initialize records
            foreach ($eligibleStudents as $student) {
                AttendanceRecord::create([
                    'attendance_session_id' => $session->id,
                    'student_profile_id' => $student->id,
                    'status' => 'absent', // default
                ]);
            }

            return $session->load('records.student');
        });
    }

    public function updateBulkRecords(AttendanceSession $session, array $recordsData, $user)
    {
        return DB::transaction(function () use ($session, $recordsData, $user) {
            // Lock enforcement
            if ($session->isLocked()) {
                if (!$user->hasPermission('attendance.override_lock')) {
                    throw ValidationException::withMessages(['session' => 'Editing window for this session has expired.']);
                }
            }

            // Auth check
            $assignment = $session->teacherAssignment;
            if (!$user->hasPermission('attendance.override_lock') && !$user->hasPermission('attendance.view_all')) {
                if (!$user->teacherProfile || $user->teacherProfile->id !== $assignment->teacher_profile_id) {
                    throw ValidationException::withMessages(['teacher_assignment_id' => 'Unauthorized to modify this session.']);
                }
            }

            // Process records
            foreach ($recordsData as $recordData) {
                $studentId = $recordData['student_profile_id'];
                
                // Security: verify student is eligible and belongs to session
                $record = AttendanceRecord::where('attendance_session_id', $session->id)
                    ->where('student_profile_id', $studentId)
                    ->first();
                    
                if (!$record) {
                    throw ValidationException::withMessages(['student_profile_id' => "Student ID {$studentId} is not in the eligible roster for this session."]);
                }

                $record->update([
                    'status' => $recordData['status'],
                    'remarks' => $recordData['remarks'] ?? null,
                ]);
            }

            return $session->fresh('records.student');
        });
    }

    public function getStudentStats(StudentProfile $student)
    {
        $records = AttendanceRecord::with(['session.teacherAssignment.unit'])
            ->where('student_profile_id', $student->id)
            ->get();

        $statsByUnit = [];
        
        foreach ($records as $record) {
            $unitId = $record->session->teacherAssignment->unit_id;
            $unit = $record->session->teacherAssignment->unit;
            
            if (!isset($statsByUnit[$unitId])) {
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
                ? round(($attended / $stat['denominator']) * 100, 2) 
                : 0;
        }

        return array_values($statsByUnit);
    }
}