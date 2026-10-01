<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\TeacherProfile;
use App\Services\TeacherService;
use App\Http\Requests\StoreTeacherRequest;
use App\Http\Requests\UpdateTeacherRequest;
use App\Http\Resources\TeacherResource;
use App\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
class TeacherController extends Controller {
    use ApiResponse, AuthorizesRequests;
    protected $teacherService;
    public function __construct(TeacherService $teacherService) {
        $this->teacherService = $teacherService;
    }
    public function index(Request $request) {
        $this->authorize('viewAny', TeacherProfile::class);
        $query = TeacherProfile::with(["user", "departments"]);
        if ($request->filled("search")) {
            $search = $request->search;
            $query->where("employee_number", "like", "%{$search}%")
                  ->orWhere("first_name", "like", "%{$search}%")
                  ->orWhere("last_name", "like", "%{$search}%");
        }
        if ($request->filled("department_id")) {
            $query->whereHas("departments", function ($q) use ($request) {
                $q->where("departments.id", $request->department_id);
            });
        }
        if ($request->filled("status")) {
            $query->where("status", $request->status);
        }
        $teachers = $query->paginate($request->get("per_page", 15));
        return TeacherResource::collection($teachers);
    }
    public function store(StoreTeacherRequest $request) {
        $this->authorize('create', TeacherProfile::class);
        $teacher = $this->teacherService->createTeacher($request->validated());
        return $this->successResponse(new TeacherResource($teacher), "Teacher created successfully", 201);
    }
    public function show(TeacherProfile $teacher) {
        $this->authorize('view', $teacher);
        return $this->successResponse(new TeacherResource($teacher->load(["user", "departments"])));
    }
    public function update(UpdateTeacherRequest $request, TeacherProfile $teacher) {
        $this->authorize('update', $teacher);
        $updated = $this->teacherService->updateTeacher($teacher, $request->validated(), $request->user());
        return $this->successResponse(new TeacherResource($updated), "Teacher updated successfully");
    }
    public function destroy(TeacherProfile $teacher) {
        $this->authorize('delete', $teacher);
        $teacher->delete();
        return $this->successResponse(null, "Teacher deleted successfully");
    }
}
