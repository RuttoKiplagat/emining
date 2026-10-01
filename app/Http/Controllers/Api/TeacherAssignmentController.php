<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TeacherAssignment;
use App\Services\TeacherAssignmentService;
use App\Http\Requests\StoreTeacherAssignmentRequest;
use App\Http\Resources\TeacherAssignmentResource;
use Illuminate\Http\Request;

class TeacherAssignmentController extends Controller
{
    public function __construct(private TeacherAssignmentService $assignmentService) {}

    public function index()
    {
        $this->authorize('viewAny', TeacherAssignment::class);
        $assignments = TeacherAssignment::with(['teacherProfile', 'unit', 'classGroup'])->paginate();
        return TeacherAssignmentResource::collection($assignments)->additional(['success' => true, 'message' => 'Assignments retrieved successfully.']);
    }

    public function store(StoreTeacherAssignmentRequest $request)
    {
        $this->authorize('create', TeacherAssignment::class);
        $assignment = $this->assignmentService->assignTeacher($request->validated());
        return (new TeacherAssignmentResource($assignment->load(['teacherProfile', 'unit', 'classGroup'])))
            ->additional(['success' => true, 'message' => 'Teacher assigned successfully.']);
    }

    public function destroy(TeacherAssignment $teacherAssignment)
    {
        $this->authorize('delete', $teacherAssignment);
        $this->assignmentService->removeAssignment($teacherAssignment);
        return response()->json(['success' => true, 'message' => 'Assignment removed successfully.']);
    }
}