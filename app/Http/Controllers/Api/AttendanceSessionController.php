<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\AttendanceSession;
use App\Http\Requests\Attendance\CreateAttendanceSessionRequest;
use App\Http\Requests\Attendance\BulkUpdateAttendanceRequest;
use App\Services\AttendanceService;
use App\Http\Resources\AttendanceSessionResource;
use Illuminate\Http\Request;

class AttendanceSessionController extends Controller
{
    public function __construct(private AttendanceService $service) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', AttendanceSession::class);
        $query = AttendanceSession::with(['teacherAssignment.unit', 'teacherAssignment.classGroup']);
        
        if (!$request->user()->hasPermission('attendance.view_all') && $request->user()->teacherProfile) {
            $query->whereHas('teacherAssignment', function($q) use ($request) {
                $q->where('teacher_profile_id', $request->user()->teacherProfile->id);
            });
        }
        
        return AttendanceSessionResource::collection($query->get());
    }

    public function store(CreateAttendanceSessionRequest $request)
    {
        $this->authorize('create', AttendanceSession::class);
        $session = $this->service->createSession($request->validated(), $request->user());
        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Session created.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(AttendanceSession $attendanceSession)
    {
        $this->authorize('view', $attendanceSession);
        return new AttendanceSessionResource($attendanceSession->load(['records.student', 'teacherAssignment.unit', 'teacherAssignment.classGroup']));
    }

    public function updateRecords(BulkUpdateAttendanceRequest $request, AttendanceSession $attendanceSession)
    {
        $this->authorize('update', $attendanceSession);
        $session = $this->service->updateBulkRecords($attendanceSession, $request->validated('records'), $request->user());
        return (new AttendanceSessionResource($session))
            ->additional(['success' => true, 'message' => 'Attendance updated successfully.']);
    }
}