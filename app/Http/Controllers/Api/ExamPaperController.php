<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPaper;
use App\Services\ExaminationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExamPaperController extends Controller
{
    protected $examService;

    public function __construct(ExaminationService $examService)
    {
        $this->examService = $examService;
    }

    public function index()
    {
        Gate::authorize('viewAny', ExamPaper::class);

        return response()->json([
            'success' => true,
            'data' => ExamPaper::with(['examPeriod', 'unit'])->get(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', ExamPaper::class);

        $validated = $request->validate([
            'exam_period_id' => 'required|exists:exam_periods,id',
            'unit_id' => 'required|exists:units,id',
            'exam_date' => 'nullable|date',
            'duration_minutes' => 'nullable|integer|min:1',
            'max_score' => 'required|numeric|min:0',
            'weight' => 'required|numeric|min:0',
        ]);

        $paper = ExamPaper::create($validated);

        return response()->json([
            'success' => true,
            'data' => $paper,
            'message' => 'Exam paper created successfully',
        ], 201);
    }

    public function show(ExamPaper $examPaper)
    {
        Gate::authorize('view', $examPaper);
        
        $examPaper->load(['examPeriod', 'unit', 'marks.student.user']);

        return response()->json([
            'success' => true,
            'data' => [
                'exam_paper' => $examPaper,
                'eligible_students' => $this->examService->getEligibleStudents($examPaper)->load('user'),
            ]
        ]);
    }

    public function update(Request $request, ExamPaper $examPaper)
    {
        Gate::authorize('update', $examPaper);

        $validated = $request->validate([
            'exam_date' => 'nullable|date',
            'duration_minutes' => 'nullable|integer|min:1',
            'max_score' => 'sometimes|required|numeric|min:0',
            'weight' => 'sometimes|required|numeric|min:0',
            'status' => 'sometimes|in:draft,scheduled,marks_entry,submitted,approved,locked',
        ]);

        $examPaper->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Exam paper updated successfully',
            'data' => $examPaper,
        ]);
    }

    public function submitMarks(Request $request, ExamPaper $examPaper)
    {
        Gate::authorize('score', $examPaper);

        $validated = $request->validate([
            'marks' => 'required|array',
            'marks.*.student_profile_id' => 'required|exists:student_profiles,id',
            'marks.*.score' => 'nullable|numeric|min:0',
            'marks.*.is_absent' => 'boolean',
            'marks.*.irregularity_reported' => 'boolean',
            'marks.*.remarks' => 'nullable|string',
        ]);

        $overrideLock = $request->user()->can('examination.override_lock');

        $this->examService->submitMarks($examPaper, $validated['marks'], $overrideLock);

        return response()->json([
            'success' => true,
            'message' => 'Marks submitted successfully',
        ]);
    }
}