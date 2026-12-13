<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceRecordResource;
use App\Models\AttendanceRecord;
use App\Models\Permission;
use App\Services\AttendanceService;
use Illuminate\Http\Request;

class StudentAttendanceController extends Controller
{
    public function __construct(private AttendanceService $service) {}

    public function getMyAttendance(Request $request)
    {
        $user = $request->user();
        if (! $user->hasRole('student')) {
            abort(403, 'Unauthorized. Attendance self-view is restricted to students.');
        }

        if (Permission::where('slug', 'attendance.view_own')->exists() && ! $user->hasPermission('attendance.view_own')) {
            abort(403, 'Unauthorized. Missing attendance self-view permission.');
        }

        $student = $user->studentProfile;
        if (! $student) {
            return response()->json([
                'success' => true,
                'message' => 'Attendance retrieved',
                'data' => [
                    'has_profile' => false,
                    'stats' => [],
                    'records' => [],
                ],
            ]);
        }

        $records = AttendanceRecord::with(['session.teacherAssignment.unit', 'session.teacherAssignment.classGroup'])
            ->where('student_profile_id', $student->id)
            ->orderBy('created_at', 'desc')
            ->get();
        $stats = $this->service->getStudentStats($student, $records);

        return response()->json([
            'success' => true,
            'message' => 'Attendance retrieved',
            'data' => [
                'has_profile' => true,
                'stats' => $stats,
                'records' => AttendanceRecordResource::collection($records),
            ],
        ]);
    }
}
