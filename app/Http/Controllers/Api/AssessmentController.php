<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Models\AssessmentScore;
use App\Models\TeacherAssignment;
use App\Services\AssessmentService;
use App\Services\ResultConsolidationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AssessmentController extends Controller
{
    protected $assessmentService;

    public function __construct(AssessmentService $assessmentService)
    {
        $this->assessmentService = $assessmentService;
    }

    public function index(Request $request)
    {
        Gate::authorize('viewAny', Assessment::class);

        // Teachers see only their own assessments; authorized staff see all
        $user = $request->user();
        $query = Assessment::with(['assessmentType', 'teacherAssignment.unit', 'teacherAssignment.classGroup']);

        if (! $user->hasPermission('assessments.view_all')) {
            $teacherId = $user->teacherProfile?->id;
            if (! $teacherId) {
                return response()->json(['success' => true, 'data' => []]);
            }
            $query->whereHas('teacherAssignment', function ($q) use ($teacherId) {
                $q->where('teacher_profile_id', $teacherId);
            });
        }

        return response()->json([
            'success' => true,
            'data' => $query->latest('id')->get(),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        Gate::authorize('create', Assessment::class);

        $validated = $request->validate([
            'teacher_assignment_id' => 'required|exists:teacher_assignments,id',
            'assessment_type_id' => 'required|exists:assessment_types,id',
            'title' => 'required|string|max:255',
            'max_score' => 'required|numeric|min:0',
            'weight' => 'required|numeric|min:0',
            'due_date' => 'nullable|date',
        ]);

        $assessment = DB::transaction(function () use ($validated, $user) {
            $assignment = TeacherAssignment::where('id', $validated['teacher_assignment_id'])
                ->lockForUpdate()
                ->firstOrFail();

            $isPrivilegedAll = $user->isSuperAdmin()
                || (! $user->hasRole('teacher') && $user->hasPermission('assessments.view_all'));

            if (! $isPrivilegedAll) {
                if (! $user->teacherProfile || (int) $assignment->teacher_profile_id !== (int) $user->teacherProfile->id) {
                    abort(403, 'Unauthorized');
                }
                if (! $assignment->isActive()) {
                    abort(403, 'Cannot create assessments for an inactive, completed, or cancelled teaching assignment.');
                }
            }

            if (! $assignment->isActive()) {
                throw ValidationException::withMessages([
                    'teacher_assignment_id' => 'Cannot create assessments for an inactive, completed, or cancelled teaching assignment.',
                ]);
            }

            app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                (int) $assignment->unit_id,
                (int) $assignment->semester_id,
                null,
                'create assessments'
            );

            return Assessment::create($validated);
        });

        return response()->json([
            'success' => true,
            'message' => 'Assessment created successfully',
            'data' => $assessment,
        ], 201);
    }

    public function show(Request $request, Assessment $assessment)
    {
        Gate::authorize('view', $assessment);

        $assessment->load(['assessmentType', 'teacherAssignment.unit', 'teacherAssignment.classGroup', 'scores.student.user:id,name,username,email']);

        $eligibleStudents = $this->assessmentService->getEligibleStudents($assessment)->load('user:id,name,username,email');
        $user = $request->user();
        $canViewSensitivePii = $user && ($user->isSuperAdmin() || $user->hasPermission('students.view_all'));

        if (! $canViewSensitivePii) {
            $sensitiveFields = ['national_id', 'date_of_birth', 'phone', 'alternative_phone', 'address'];
            $eligibleStudents->each->makeHidden($sensitiveFields);
            $assessment->scores->each(function ($score) use ($sensitiveFields) {
                if ($score->student) {
                    $score->student->makeHidden($sensitiveFields);
                }
            });
        }

        return response()->json([
            'success' => true,
            'data' => [
                'assessment' => $assessment,
                'eligible_students' => $eligibleStudents,
                'is_editable' => $this->assessmentService->isEditable($assessment),
            ],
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

        $updated = DB::transaction(function () use ($request, $assessment, $validated) {
            $locked = Assessment::with('teacherAssignment')
                ->where('id', $assessment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $locked->teacherAssignment || ! $locked->teacherAssignment->isActive()) {
                if (! $request->user()->isSuperAdmin()) {
                    abort(403, 'Cannot modify historical assessments belonging to a non-active teaching assignment.');
                }
            }

            $overrideLock = $request->user()->hasPermission('assessment.override_lock');

            if ($locked->status === 'locked' && ! $overrideLock) {
                abort(403, 'Cannot modify a locked assessment without lock override permission.');
            }

            if (! $this->assessmentService->isEditable($locked) && ! $overrideLock) {
                throw ValidationException::withMessages([
                    'assessment' => 'This assessment is past the editing window or is no longer editable.',
                ]);
            }

            if (array_key_exists('max_score', $validated)) {
                $highestScore = AssessmentScore::where('assessment_id', $locked->id)->max('score');
                if ($highestScore !== null && (float) $validated['max_score'] < (float) $highestScore) {
                    throw ValidationException::withMessages([
                        'max_score' => "Maximum marks cannot be lower than an already recorded student score ({$highestScore}).",
                    ]);
                }
            }

            $currentStatus = $locked->status instanceof \BackedEnum ? $locked->status->value : (string) $locked->status;
            if (array_key_exists('status', $validated)) {
                $nextStatus = $validated['status'];
                if ($currentStatus === 'published' && $nextStatus === 'draft' && ! $overrideLock) {
                    if (AssessmentScore::where('assessment_id', $locked->id)->exists()) {
                        throw ValidationException::withMessages([
                            'status' => 'Cannot revert a published assessment with recorded marks back to draft.',
                        ]);
                    }
                }
            }

            $affectedKeys = array_intersect(array_keys($validated), ['status', 'max_score', 'weight']);
            if ($affectedKeys !== [] && $locked->teacherAssignment) {
                app(ResultConsolidationService::class)->assertUnitSemesterNotPublishedOrFrozen(
                    (int) $locked->teacherAssignment->unit_id,
                    (int) $locked->teacherAssignment->semester_id,
                    null,
                    'update assessment scoring configuration'
                );
            }

            $locked->update($validated);

            if ($affectedKeys !== [] && $locked->teacherAssignment) {
                app(ResultConsolidationService::class)->invalidateUnpublishedApprovals(
                    (int) $locked->teacherAssignment->unit_id,
                    (int) $locked->teacherAssignment->semester_id,
                    "Assessment '{$locked->title}' updated (".implode(', ', $affectedKeys).')',
                    (int) $request->user()->id
                );
            }

            return $locked->fresh();
        });

        return response()->json([
            'success' => true,
            'message' => 'Assessment updated successfully',
            'data' => $updated,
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

        $overrideLock = $request->user()->hasPermission('assessment.override_lock');

        $this->assessmentService->submitScores($assessment, $validated['scores'], $overrideLock);

        return response()->json([
            'success' => true,
            'message' => 'Scores submitted successfully',
        ]);
    }
}
