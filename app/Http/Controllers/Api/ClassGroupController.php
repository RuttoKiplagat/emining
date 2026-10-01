<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ClassGroup;
use App\Models\StudentProfile;
use App\Services\ClassService;
use App\Http\Requests\StoreClassGroupRequest;
use App\Http\Resources\ClassGroupResource;
use Illuminate\Http\Request;

class ClassGroupController extends Controller
{
    public function __construct(private ClassService $classService) {}

    public function index()
    {
        $this->authorize('viewAny', ClassGroup::class);
        $classes = ClassGroup::withCount('students')->paginate();
        return ClassGroupResource::collection($classes)->additional(['success' => true, 'message' => 'Classes retrieved successfully.']);
    }

    public function store(StoreClassGroupRequest $request)
    {
        $this->authorize('create', ClassGroup::class);
        $class = $this->classService->createClass($request->validated());
        return (new ClassGroupResource($class))
            ->additional(['success' => true, 'message' => 'Class created successfully.'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(ClassGroup $classGroup)
    {
        $this->authorize('view', $classGroup);
        $classGroup->load('students');
        return (new ClassGroupResource($classGroup))->additional(['success' => true, 'message' => 'Class retrieved successfully.']);
    }

    public function addStudent(Request $request, ClassGroup $classGroup)
    {
        $this->authorize('update', $classGroup);
        $request->validate(['student_profile_id' => 'required|exists:student_profiles,id']);
        $student = StudentProfile::findOrFail($request->student_profile_id);
        
        $this->classService->addStudentToClass($classGroup, $student);
        return response()->json(['success' => true, 'message' => 'Student added to class successfully.']);
    }

    public function removeStudent(Request $request, ClassGroup $classGroup)
    {
        $this->authorize('update', $classGroup);
        $request->validate(['student_profile_id' => 'required|exists:student_profiles,id']);
        $student = StudentProfile::findOrFail($request->student_profile_id);
        
        $this->classService->removeStudentFromClass($classGroup, $student);
        return response()->json(['success' => true, 'message' => 'Student removed from class successfully.']);
    }
}