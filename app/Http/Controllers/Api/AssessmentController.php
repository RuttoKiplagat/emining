<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Services\AssessmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AssessmentController extends Controller
{
    protected $assessmentService;

    public function __construct(AssessmentService $assessmentService)
    {
        $this->assessmentService = $assessmentService;
    }

    public function index(Request $request)
    {
        // Teachers see their assessments, admins see all
        $user = $request->user();
        
        $query = Assessment::with(['assessmentType', 'teacherAssignment.unit', 'teacherAssignment.classGroup']);

        if ($user->hasRole('teacher')) {
            $query->whereHas('teacherAssignment', function($q) use ($user) {
                $q->where('teacher_profile_id', clone $user->teacherProfile()->select('id'));
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->get(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user(); Gate::authorize('create', Assessment::class); if ($user->hasRole('teacher') && !$user->hasPermission('assessments.create')) { $assignment = \App\Models\TeacherAssignment::findOrFail($request->teacher_assignment_id); if ($assignment->teacher_profile_id !== $user->teacherProfile->id) { abort(403, 'Unauthorized'); } }

        $validated = $request->validate([
            'teacher_assignment_id' => 'required|exists:teacher_assignments,id',
            'assessment_type_id' => 'required|exists:assessment_types,id',
            'title' => 'required|string|max:255',
            'max_score' => 'required|numeric|min:0',
            'weight' => 'required|numeric|min:0',
            'due_date' => 'nullable|date',
        ]);

        $assessment = Assessment::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Assessment created successfully',
            'data' => $assessment,
        ], 201);
    }

    public function show(Assessment $assessment)
    {
        Gate::authorize('view', $assessment);
        
        $assessment->load(['assessmentType', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'scores.student.user']);

        return response()->json([
            'success' => true,
            'data' => [
                'assessment' => $assessment,
                'eligible_students' => $this->assessmentService->getEligibleStudents($assessment)->load('user'),
                'is_editable' => $this->assessmentService->isEditable($assessment),
            ]
        ]);
    }

    public function update(Request $request, Assessment $assessment)
    {
        Gate::authorize('update', $assessment);

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'max_score' => 'sometimes|required|numeric|min:0',
            'weight' => 'sometimes|required|numeric|min:0',
            'due_date' => 'nullable|date',
            'status' => 'sometimes|in:draft,published,locked',
        ]);

        $assessment->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Assessment updated successfully',
            'data' => $assessment,
        ]);
    }

    public function submitScores(Request $request, Assessment $assessment)
    {
        Gate::authorize('score', $assessment);

        $validated = $request->validate([
            'scores' => 'required|array',
            'scores.*.student_profile_id' => 'required|exists:student_profiles,id',
            'scores.*.score' => 'required|numeric|min:0',
            'scores.*.remarks' => 'nullable|string',
        ]);

        $overrideLock = $request->user()->can('assessment.override_lock');

        $this->assessmentService->submitScores($assessment, $validated['scores'], $overrideLock);

        return response()->json([
            'success' => true,
            'message' => 'Scores submitted successfully',
        ]);
    }
}
