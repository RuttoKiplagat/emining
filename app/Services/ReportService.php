<?php

namespace App\Services;

use App\Models\StudentUnitResult;
use App\Models\StudentSemesterSummary;
use App\Models\AttendanceRecord;
use App\Models\Payment;
use App\Models\StudentAccount;
use App\Models\AdmissionApplication;
use App\Models\StudentProfile;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;

class ReportService
{
    public function getUnitPerformance(int $unitId, array $filters = [])
    {
        $query = StudentUnitResult::where('unit_id', $unitId)
            ->where('result_status', 'published')
            ->join('student_profiles', 'student_unit_results.student_profile_id', '=', 'student_profiles.id')
            ->select(
                DB::raw('COUNT(student_unit_results.id) as total_students'),
                DB::raw('AVG(student_unit_results.total_score) as average_score'),
                DB::raw('MAX(student_unit_results.total_score) as highest_score'),
                DB::raw('MIN(student_unit_results.total_score) as lowest_score'),
                DB::raw('SUM(CASE WHEN student_unit_results.is_passing = 1 THEN 1 ELSE 0 END) as pass_count'),
                DB::raw('SUM(CASE WHEN student_unit_results.is_passing = 0 THEN 1 ELSE 0 END) as fail_count')
            );

        if (!empty($filters['academic_year_id'])) {
            $query->where('student_unit_results.academic_year_id', $filters['academic_year_id']);
        }
        if (!empty($filters['semester_id'])) {
            $query->where('student_unit_results.semester_id', $filters['semester_id']);
        }
        
        $stats = $query->first();

        $unit = Unit::findOrFail($unitId);

        return [
            'unit' => $unit,
            'stats' => $stats,
            'pass_rate' => $stats->total_students > 0 ? round(($stats->pass_count / $stats->total_students) * 100, 2) : 0,
            'fail_rate' => $stats->total_students > 0 ? round(($stats->fail_count / $stats->total_students) * 100, 2) : 0,
        ];
    }

    public function getStudentTranscript(int $studentId)
    {
        $student = StudentProfile::with('program')->findOrFail($studentId);
        
        $summaries = StudentSemesterSummary::where('student_profile_id', $studentId)
            ->with(['academicYear', 'semester'])
            ->orderBy('academic_year_id')
            ->orderBy('semester_id')
            ->get();

        $results = StudentUnitResult::where('student_profile_id', $studentId)
            ->where('result_status', 'published')
            ->with(['unit'])
            ->orderBy('academic_year_id')
            ->orderBy('semester_id')
            ->get()
            ->groupBy(function($result) {
                return $result->academic_year_id . '-' . $result->semester_id;
            });

        $transcript = [];
        foreach ($summaries as $summary) {
            $key = $summary->academic_year_id . '-' . $summary->semester_id;
            $transcript[] = [
                'summary' => $summary,
                'results' => $results->get($key, collect([]))
            ];
        }

        return [
            'student' => $student,
            'transcript' => $transcript
        ];
    }

    public function getAttendanceDeficits(float $threshold = 75.0, array $filters = [])
    {
        $query = DB::table('attendance_records')
            ->join('attendance_sessions', 'attendance_records.attendance_session_id', '=', 'attendance_sessions.id')
            ->join('student_profiles', 'attendance_records.student_profile_id', '=', 'student_profiles.id')
            ->select(
                'student_profiles.id as student_id',
                'student_profiles.admission_number',
                'student_profiles.first_name',
                'student_profiles.last_name',
                DB::raw('COUNT(attendance_records.id) as sessions_expected'),
                DB::raw('SUM(CASE WHEN attendance_records.status = "present" THEN 1 ELSE 0 END) as sessions_attended')
            )
            ->groupBy('student_profiles.id', 'student_profiles.admission_number', 'student_profiles.first_name', 'student_profiles.last_name');

        if (!empty($filters['academic_year_id'])) {
            $query->where('attendance_sessions.academic_year_id', $filters['academic_year_id']);
        }
        if (!empty($filters['semester_id'])) {
            $query->where('attendance_sessions.semester_id', $filters['semester_id']);
        }

        // Apply threshold filtering using HAVING
        $query->having(DB::raw('(SUM(CASE WHEN attendance_records.status = "present" THEN 1 ELSE 0 END) * 100.0 / COUNT(attendance_records.id))'), '<', $threshold);

        return $query->paginate(25);
    }

    public function getFeeCollection(array $filters = [])
    {
        $query = Payment::where('status', 'completed');

        if (!empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', $filters['academic_year_id']);
        }
        if (!empty($filters['semester_id'])) {
            $query->where('semester_id', $filters['semester_id']);
        }
        if (!empty($filters['from'])) {
            $query->whereDate('payment_date', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $query->whereDate('payment_date', '<=', $filters['to']);
        }

        return [
            'total_collected' => $query->sum('amount'),
            'number_of_payments' => $query->count(),
            'collection_by_method' => $query->selectRaw('payment_method, SUM(amount) as total')->groupBy('payment_method')->get()
        ];
    }

    public function getFeeDefaulters(array $filters = [])
    {
        $query = StudentAccount::where('balance', '>', 0)
            ->with(['student.program']);

        if (!empty($filters['program_id'])) {
            $query->whereHas('studentProfile', function($q) use ($filters) {
                $q->where('program_id', $filters['program_id']);
            });
        }

        return $query->paginate(25);
    }

    public function getEnrollmentStats(array $filters = [])
    {
        $query = StudentProfile::select(
                'program_id',
                'intake_id',
                DB::raw('COUNT(id) as active_students')
            )
            ->where('status', 'active')
            ->groupBy('program_id', 'intake_id')
            ->with(['program', 'intake']);

        if (!empty($filters['academic_year_id'])) {
            // Depending on how intakes relate to academic years
            $query->whereHas('intake', function($q) use ($filters) {
                $q->where('academic_year_id', $filters['academic_year_id']);
            });
        }
        if (!empty($filters['program_id'])) {
            $query->where('program_id', $filters['program_id']);
        }
        if (!empty($filters['intake_id'])) {
            $query->where('intake_id', $filters['intake_id']);
        }

        return $query->get();
    }

    public function getAdmissionsFunnel(array $filters = [])
    {
        $query = AdmissionApplication::select('status', DB::raw('COUNT(id) as count'))
            ->groupBy('status');

        if (!empty($filters['intake_id'])) {
            $query->where('intake_id', $filters['intake_id']);
        }

        $results = $query->get();
        $total = $results->sum('count');

        $funnel = [];
        foreach ($results as $result) {
            $funnel[] = [
                'status' => $result->status,
                'count' => $result->count,
                'percentage' => $total > 0 ? round(($result->count / $total) * 100, 2) : 0
            ];
        }

        return [
            'total' => $total,
            'funnel' => $funnel
        ];
    }
}

