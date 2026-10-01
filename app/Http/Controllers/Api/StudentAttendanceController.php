<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Services\AttendanceService;
use App\Models\AttendanceRecord;
use App\Http\Resources\AttendanceRecordResource;
use Illuminate\Http\Request;

class StudentAttendanceController extends Controller
{
    public function __construct(private AttendanceService $service) {}

    public function getMyAttendance(Request $request)
    {
        $student = $request->user()->studentProfile;
        if (!$student) {
            abort(403, 'Unauthorized. Not a student.');
        }

        $stats = $this->service->getStudentStats($student);
        $records = AttendanceRecord::with(['session.teacherAssignment.unit'])
            ->where('student_profile_id', $student->id)
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Attendance retrieved',
            'data' => [
                'stats' => $stats,
                'records' => AttendanceRecordResource::collection($records),
            ]
        ]);
    }
}