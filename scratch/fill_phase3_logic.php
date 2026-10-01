<?php

$files = [
    'app/Http/Requests/StoreStudentRequest.php' => '<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
class StoreStudentRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            "first_name" => "required|string|max:100",
            "last_name" => "required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email",
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "alternative_phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "program_id" => "required|exists:programs,id",
            "intake_id" => "required|exists:intakes,id",
            "guardians" => "nullable|array",
            "guardians.*.full_name" => "required_with:guardians|string|max:150",
            "guardians.*.relationship" => "required_with:guardians|string|max:50",
            "guardians.*.phone" => "required_with:guardians|string|max:50",
            "guardians.*.email" => "nullable|email",
            "guardians.*.is_primary" => "boolean",
            "guardians.*.is_emergency_contact" => "boolean",
        ];
    }
}
',
    'app/Http/Requests/UpdateStudentRequest.php' => '<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
use App\Enums\StudentStatus;
use Illuminate\Validation\Rules\Enum;
class UpdateStudentRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        $studentId = $this->route("student")->user_id;
        return [
            "first_name" => "sometimes|required|string|max:100",
            "last_name" => "sometimes|required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email,".$studentId,
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "alternative_phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "program_id" => "sometimes|required|exists:programs,id",
            "intake_id" => "sometimes|required|exists:intakes,id",
            "status" => ["sometimes", "required", new Enum(StudentStatus::class)],
            "status_reason" => "nullable|string",
            "guardians" => "nullable|array",
            "guardians.*.full_name" => "required_with:guardians|string|max:150",
            "guardians.*.relationship" => "required_with:guardians|string|max:50",
            "guardians.*.phone" => "required_with:guardians|string|max:50",
        ];
    }
}
',
    'app/Http/Requests/StoreTeacherRequest.php' => '<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
class StoreTeacherRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        return [
            "employee_number" => "required|string|unique:teacher_profiles,employee_number",
            "first_name" => "required|string|max:100",
            "last_name" => "required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email",
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "hire_date" => "nullable|date",
            "department_ids" => "nullable|array",
            "department_ids.*" => "exists:departments,id",
        ];
    }
}
',
    'app/Http/Requests/UpdateTeacherRequest.php' => '<?php
namespace App\Http\Requests;
use Illuminate\Foundation\Http\FormRequest;
use App\Enums\TeacherStatus;
use Illuminate\Validation\Rules\Enum;
class UpdateTeacherRequest extends FormRequest {
    public function authorize(): bool { return true; }
    public function rules(): array {
        $teacherId = $this->route("teacher")->user_id;
        $profileId = $this->route("teacher")->id;
        return [
            "employee_number" => "sometimes|required|string|unique:teacher_profiles,employee_number,".$profileId,
            "first_name" => "sometimes|required|string|max:100",
            "last_name" => "sometimes|required|string|max:100",
            "other_names" => "nullable|string|max:100",
            "email" => "nullable|email|unique:users,email,".$teacherId,
            "date_of_birth" => "nullable|date",
            "gender" => "nullable|string|in:Male,Female,Other",
            "national_id" => "nullable|string|max:50",
            "phone" => "nullable|string|max:50",
            "address" => "nullable|string",
            "hire_date" => "nullable|date",
            "status" => ["sometimes", "required", new Enum(TeacherStatus::class)],
            "department_ids" => "nullable|array",
            "department_ids.*" => "exists:departments,id",
        ];
    }
}
',
    'app/Http/Resources/StudentResource.php' => '<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class StudentResource extends JsonResource {
    public function toArray(Request $request): array {
        return [
            "id" => $this->id,
            "user_id" => $this->user_id,
            "admission_number" => $this->admission_number,
            "first_name" => $this->first_name,
            "last_name" => $this->last_name,
            "other_names" => $this->other_names,
            "email" => $this->whenLoaded("user", fn() => $this->user->email),
            "date_of_birth" => $this->date_of_birth?->format("Y-m-d"),
            "gender" => $this->gender,
            "national_id" => $this->national_id,
            "phone" => $this->phone,
            "alternative_phone" => $this->alternative_phone,
            "address" => $this->address,
            "program_id" => $this->program_id,
            "program" => $this->whenLoaded("program"),
            "intake_id" => $this->intake_id,
            "intake" => $this->whenLoaded("intake"),
            "status" => $this->status,
            "guardians" => $this->whenLoaded("guardians"),
            "created_at" => $this->created_at,
        ];
    }
}
',
    'app/Http/Resources/TeacherResource.php' => '<?php
namespace App\Http\Resources;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
class TeacherResource extends JsonResource {
    public function toArray(Request $request): array {
        return [
            "id" => $this->id,
            "user_id" => $this->user_id,
            "employee_number" => $this->employee_number,
            "first_name" => $this->first_name,
            "last_name" => $this->last_name,
            "other_names" => $this->other_names,
            "email" => $this->whenLoaded("user", fn() => $this->user->email),
            "date_of_birth" => $this->date_of_birth?->format("Y-m-d"),
            "gender" => $this->gender,
            "national_id" => $this->national_id,
            "phone" => $this->phone,
            "address" => $this->address,
            "qualifications" => $this->qualifications,
            "hire_date" => $this->hire_date?->format("Y-m-d"),
            "status" => $this->status,
            "departments" => $this->whenLoaded("departments"),
            "created_at" => $this->created_at,
        ];
    }
}
',
    'app/Http/Controllers/Api/StudentController.php' => '<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\StudentProfile;
use App\Services\StudentService;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Resources\StudentResource;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
class StudentController extends Controller {
    use ApiResponse;
    protected $studentService;
    public function __construct(StudentService $studentService) {
        $this->studentService = $studentService;
    }
    public function index(Request $request) {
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
        $student = $this->studentService->createStudent($request->validated(), $request->user());
        return $this->successResponse(new StudentResource($student), "Student created successfully", 201);
    }
    public function show(StudentProfile $student) {
        return $this->successResponse(new StudentResource($student->load(["user", "program", "intake", "guardians", "statusHistories", "documents"])));
    }
    public function update(UpdateStudentRequest $request, StudentProfile $student) {
        $updated = $this->studentService->updateStudent($student, $request->validated(), $request->user());
        return $this->successResponse(new StudentResource($updated), "Student updated successfully");
    }
    public function destroy(StudentProfile $student) {
        $student->delete();
        return $this->successResponse(null, "Student deleted successfully");
    }
}
',
    'app/Http/Controllers/Api/TeacherController.php' => '<?php
namespace App\Http\Controllers\Api;
use App\Http\Controllers\Controller;
use App\Models\TeacherProfile;
use App\Services\TeacherService;
use App\Http\Requests\StoreTeacherRequest;
use App\Http\Requests\UpdateTeacherRequest;
use App\Http\Resources\TeacherResource;
use App\Traits\ApiResponse;
use Illuminate\Http\Request;
class TeacherController extends Controller {
    use ApiResponse;
    protected $teacherService;
    public function __construct(TeacherService $teacherService) {
        $this->teacherService = $teacherService;
    }
    public function index(Request $request) {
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
        $teacher = $this->teacherService->createTeacher($request->validated());
        return $this->successResponse(new TeacherResource($teacher), "Teacher created successfully", 201);
    }
    public function show(TeacherProfile $teacher) {
        return $this->successResponse(new TeacherResource($teacher->load(["user", "departments"])));
    }
    public function update(UpdateTeacherRequest $request, TeacherProfile $teacher) {
        $updated = $this->teacherService->updateTeacher($teacher, $request->validated());
        return $this->successResponse(new TeacherResource($updated), "Teacher updated successfully");
    }
    public function destroy(TeacherProfile $teacher) {
        $teacher->delete();
        return $this->successResponse(null, "Teacher deleted successfully");
    }
}
',
    'app/Policies/StudentPolicy.php' => '<?php
namespace App\Policies;
use App\Models\User;
use App\Models\StudentProfile;
class StudentPolicy {
    public function viewAny(User $user): bool { return clone $user->hasAnyPermission(["students.view_all", "students.view_assigned"]); }
    public function view(User $user, StudentProfile $student): bool {
        if ($user->hasPermission("students.view_all")) return true;
        if ($user->hasPermission("students.view_own") && $user->id === $student->user_id) return true;
        return false;
    }
    public function create(User $user): bool { return clone $user->hasPermission("students.create"); }
    public function update(User $user, StudentProfile $student): bool {
        if ($user->hasPermission("students.update")) return true;
        if ($user->hasPermission("students.update_own_profile") && $user->id === $student->user_id) return true;
        return false;
    }
    public function delete(User $user, StudentProfile $student): bool { return clone $user->hasPermission("students.delete"); }
}
',
    'app/Policies/TeacherPolicy.php' => '<?php
namespace App\Policies;
use App\Models\User;
use App\Models\TeacherProfile;
class TeacherPolicy {
    public function viewAny(User $user): bool { return clone $user->hasPermission("teachers.view_all"); }
    public function view(User $user, TeacherProfile $teacher): bool {
        if ($user->hasPermission("teachers.view_all")) return true;
        if ($user->hasPermission("teachers.view_own") && $user->id === $teacher->user_id) return true;
        return false;
    }
    public function create(User $user): bool { return clone $user->hasPermission("teachers.manage"); }
    public function update(User $user, TeacherProfile $teacher): bool {
        if ($user->hasPermission("teachers.manage")) return true;
        if ($user->hasPermission("teachers.update_own_profile") && $user->id === $teacher->user_id) return true;
        return false;
    }
    public function delete(User $user, TeacherProfile $teacher): bool { return clone $user->hasPermission("teachers.manage"); }
}
'
];

foreach ($files as $path => $content) {
    file_put_contents(__DIR__ . '/../' . $path, $content);
    echo "Wrote $path\n";
}
