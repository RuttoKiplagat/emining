<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\StudentProfile;
use App\Services\StudentService;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Resources\StudentResource;
use App\Traits\ApiResponse;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
class StudentController extends Controller {
    use ApiResponse, AuthorizesRequests;
    protected $studentService;
    public function __construct(StudentService $studentService) {
        $this->studentService = $studentService;
    }
    public function index(Request $request) {
        $this->authorize('viewAny', StudentProfile::class);
        $query = StudentProfile::with(["program", "intake", "user"]);
        if ($request->filled("search")) {
            $search = $request->search;
            $query->where("admission_number", "like", "%{$search}%")
                  ->orWhere("first_name", "like", "%{$search}%")
                  ->orWhere("last_name", "like", "%{$search}%");
        }
        if ($request->filled("program_id")) {
            $query->where("program_id", $request->program_id);
        }
        if ($request->filled("intake_id")) {
            $query->where("intake_id", $request->intake_id);
        }
        if ($request->filled("status")) {
            $query->where("status", $request->status);
        }
        $students = $query->paginate($request->get("per_page", 15));
        return StudentResource::collection($students);
    }
    public function store(StoreStudentRequest $request) {
        $this->authorize('create', StudentProfile::class);
        $student = $this->studentService->createStudent($request->validated(), $request->user());
        return $this->successResponse(new StudentResource($student), "Student created successfully", 201);
    }
    public function show(StudentProfile $student) {
        $this->authorize('view', $student);
        return $this->successResponse(new StudentResource($student->load(["user", "program", "intake", "guardians", "statusHistories", "documents"])));
    }
    public function update(UpdateStudentRequest $request, StudentProfile $student) {
        $this->authorize('update', $student);
        $updated = $this->studentService->updateStudent($student, $request->validated(), $request->user());
        return $this->successResponse(new StudentResource($updated), "Student updated successfully");
    }
    public function destroy(StudentProfile $student) {
        $this->authorize('delete', $student);
        $student->delete();
        return $this->successResponse(null, "Student deleted successfully");
    }
}
