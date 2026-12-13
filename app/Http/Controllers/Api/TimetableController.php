<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Enums\TimetableStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreTimetableEntryRequest;
use App\Http\Requests\UpdateTimetableEntryRequest;
use App\Models\StudentEnrollment;
use App\Models\TeacherAvailability;
use App\Models\TimetableEntry;
use App\Models\UnitRegistration;
use App\Services\TimetableService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class TimetableController extends Controller
{
    public function __construct(protected TimetableService $service) {}

    public function lookups(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', TimetableEntry::class);
        if (! $request->user()->isSuperAdmin() && ! $request->user()->hasPermission('timetable.manage')) {
            abort(403, 'Only authorized timetable administrators can access scheduling lookups.');
        }

        $filters = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'class_group_id' => ['nullable', 'integer', 'min:1'],
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->service->getLookups($filters),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', TimetableEntry::class);

        $user = $request->user();
        $isManager = $user->isSuperAdmin() || $user->hasPermission('timetable.manage');

        $query = TimetableEntry::with([
            'room:id,name,code,type,capacity,building,floor,is_active',
            'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
            'teacherAssignment.teacherProfile:id,employee_number,first_name,last_name,status',
            'teacherAssignment.unit:id,code,name',
            'teacherAssignment.classGroup:id,code,name,capacity,program_id',
            'teacherAssignment.semester:id,academic_year_id,code,name',
            'teacherAssignment.academicYear:id,code,name',
            'publisher:id,name,username',
        ])->whereHas('teacherAssignment');

        // Restrict students, teachers & non-manager viewers strictly to published active entries in their scope
        if (! $isManager) {
            $query->published();

            if ($user->hasRole('teacher')) {
                $teacherId = $user->teacherProfile?->id;
                if (! $teacherId) {
                    return response()->json(['data' => []]);
                }
                $query->whereHas('teacherAssignment', function ($q) use ($teacherId) {
                    $q->where('teacher_profile_id', $teacherId)
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                });
            } elseif ($user->hasRole('student')) {
                $student = $user->studentProfile;
                if (! $student) {
                    return response()->json(['data' => []]);
                }

                $studentStatus = $student->status instanceof StudentStatus
                    ? $student->status
                    : StudentStatus::tryFrom((string) $student->status);
                if ($studentStatus && $studentStatus !== StudentStatus::ACTIVE) {
                    return response()->json(['data' => []]);
                }

                $enrollments = StudentEnrollment::where('student_profile_id', $student->id)->get();
                $closedAyIds = $enrollments
                    ->groupBy('academic_year_id')
                    ->filter(fn ($group) => $group->every(function (StudentEnrollment $e) {
                        $st = $e->status instanceof EnrollmentStatus ? $e->status : EnrollmentStatus::tryFrom((string) $e->status);

                        return ! in_array($st, [EnrollmentStatus::ACTIVE, EnrollmentStatus::PENDING], true);
                    }))
                    ->keys()
                    ->map(fn ($id) => (int) $id)
                    ->all();

                $classIds = DB::table('class_student')
                    ->join('classes', 'classes.id', '=', 'class_student.class_group_id')
                    ->where('class_student.student_profile_id', $student->id)
                    ->where('class_student.status', 'active')
                    ->whereNull('classes.deleted_at')
                    ->when(! empty($closedAyIds), fn ($q) => $q->whereNotIn('classes.academic_year_id', $closedAyIds))
                    ->pluck('class_student.class_group_id')
                    ->all();

                $query->whereHas('teacherAssignment', function ($q) use ($classIds) {
                    $q->whereIn('class_group_id', $classIds ?: [-1])
                        ->where('status', TeacherAssignmentStatus::ACTIVE->value);
                });

                // Apply dropped-unit filtering identical to StudentTimetableController
                $regs = UnitRegistration::with(['items:id,unit_registration_id,unit_id,status'])
                    ->where('student_profile_id', $student->id)
                    ->get();
                $activeRegPairs = [];
                $droppedRegPairs = [];
                foreach ($regs as $reg) {
                    foreach ($reg->items as $it) {
                        $k = ((int) $reg->semester_id).':'.((int) $it->unit_id);
                        if (strtolower((string) $it->status) === 'dropped') {
                            $droppedRegPairs[$k] = true;
                        } elseif ($reg->status !== 'rejected') {
                            $activeRegPairs[$k] = true;
                        }
                    }
                }

                $entries = $query->orderBy('day_of_week')->orderBy('start_time')->get()
                    ->filter(function (TimetableEntry $entry) use ($activeRegPairs, $droppedRegPairs) {
                        $ta = $entry->teacherAssignment;
                        if (! $ta) {
                            return false;
                        }
                        $k = ((int) $ta->semester_id).':'.((int) $ta->unit_id);

                        return ! (isset($droppedRegPairs[$k]) && ! isset($activeRegPairs[$k]));
                    })
                    ->values();

                return response()->json(['data' => $entries]);
            } else {
                $query->whereHas('teacherAssignment', fn ($q) => $q->where('status', TeacherAssignmentStatus::ACTIVE->value));
            }
        }

        // Apply optional query filters cleanly
        if ($request->filled('academic_year_id')) {
            $ayId = (int) $request->input('academic_year_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('academic_year_id', $ayId));
        }
        if ($request->filled('semester_id')) {
            $semId = (int) $request->input('semester_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('semester_id', $semId));
        }
        if ($request->filled('program_id')) {
            $progId = (int) $request->input('program_id');
            $query->whereHas('teacherAssignment.classGroup', fn ($q) => $q->where('program_id', $progId));
        }
        if ($request->filled('class_group_id')) {
            $clsId = (int) $request->input('class_group_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('class_group_id', $clsId));
        }
        if ($request->filled('teacher_profile_id')) {
            $tId = (int) $request->input('teacher_profile_id');
            $query->whereHas('teacherAssignment', fn ($q) => $q->where('teacher_profile_id', $tId));
        }
        if ($request->filled('room_id')) {
            $query->where('room_id', (int) $request->input('room_id'));
        }
        if ($request->filled('day_of_week') && $request->input('day_of_week') !== 'all') {
            $query->where('day_of_week', (int) $request->input('day_of_week'));
        }
        if ($request->filled('type') && $request->input('type') !== 'all') {
            $query->where('type', (string) $request->input('type'));
        }
        if ($isManager && $request->filled('status') && $request->input('status') !== 'all') {
            $query->where('status', (string) $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = trim((string) $request->input('search'));
            $query->where(function ($q) use ($term) {
                $q->whereHas('room', fn ($rq) => $rq->where('name', 'like', "%{$term}%")->orWhere('code', 'like', "%{$term}%"))
                    ->orWhereHas('teacherAssignment.unit', fn ($uq) => $uq->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))
                    ->orWhereHas('teacherAssignment.classGroup', fn ($cq) => $cq->where('code', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))
                    ->orWhereHas('teacherAssignment.teacherProfile', fn ($tq) => $tq->where('first_name', 'like', "%{$term}%")->orWhere('last_name', 'like', "%{$term}%")->orWhere('employee_number', 'like', "%{$term}%"));
            });
        }

        $stats = null;
        if ($isManager) {
            $statusCounts = (clone $query)
                ->setEagerLoads([])
                ->reorder()
                ->selectRaw("COALESCE(NULLIF(status, ''), 'published') as st, COUNT(*) as total")
                ->groupBy('st')
                ->pluck('total', 'st')
                ->all();
            $stats = [
                'total' => array_sum(array_map('intval', $statusCounts)),
                'published' => (int) ($statusCounts[TimetableStatus::PUBLISHED->value] ?? 0),
                'draft' => (int) ($statusCounts[TimetableStatus::DRAFT->value] ?? 0),
                'archived' => (int) ($statusCounts[TimetableStatus::ARCHIVED->value] ?? 0),
            ];
        }

        $query->orderBy('day_of_week')->orderBy('start_time');

        if ($request->filled('per_page')) {
            $perPage = max(1, min(200, (int) $request->input('per_page')));
            $paginator = $query->paginate($perPage);

            return response()->json([
                'data' => $paginator->items(),
                'stats' => $stats,
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem() ?? 0,
                    'to' => $paginator->lastItem() ?? 0,
                ],
            ]);
        }

        $entries = $query->get();

        $payload = ['data' => $entries];
        if ($stats !== null) {
            $payload['stats'] = $stats;
        }

        return response()->json($payload);
    }

    public function store(StoreTimetableEntryRequest $request): JsonResponse
    {
        Gate::authorize('create', TimetableEntry::class);

        $entry = $this->service->createEntry($request->validated(), $request->user());
        $entry->load([
            'room:id,name,code,type,capacity,building,floor',
            'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
            'teacherAssignment.teacherProfile:id,employee_number,first_name,last_name',
            'teacherAssignment.unit:id,code,name',
            'teacherAssignment.classGroup:id,code,name,capacity',
            'teacherAssignment.semester:id,code,name',
        ]);

        return response()->json([
            'data' => $entry,
            'warnings' => $this->service->getLastWarnings(),
        ], 201);
    }

    public function update(UpdateTimetableEntryRequest $request, TimetableEntry $timetableEntry): JsonResponse
    {
        Gate::authorize('update', $timetableEntry);

        $entry = $this->service->updateEntry($timetableEntry, $request->validated(), $request->user());
        $entry->load([
            'room:id,name,code,type,capacity,building,floor',
            'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
            'teacherAssignment.teacherProfile:id,employee_number,first_name,last_name',
            'teacherAssignment.unit:id,code,name',
            'teacherAssignment.classGroup:id,code,name,capacity',
            'teacherAssignment.semester:id,code,name',
        ]);

        return response()->json([
            'data' => $entry,
            'warnings' => $this->service->getLastWarnings(),
        ]);
    }

    public function destroy(Request $request, TimetableEntry $timetableEntry): JsonResponse
    {
        Gate::authorize('delete', $timetableEntry);

        $this->service->deleteEntry($timetableEntry, $request->user());

        return response()->json(null, 204);
    }

    public function checkConflicts(Request $request): JsonResponse
    {
        Gate::authorize('create', TimetableEntry::class);

        $validated = $request->validate([
            'teacher_assignment_id' => ['required', 'integer', 'min:1'],
            'room_id' => ['required', 'integer', 'min:1'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'string', 'max:8'],
            'end_time' => ['required', 'string', 'max:8'],
            'exclude_entry_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $preview = $this->service->previewConflicts(
            $validated,
            ! empty($validated['exclude_entry_id']) ? (int) $validated['exclude_entry_id'] : null
        );

        return response()->json([
            'success' => true,
            'data' => $preview,
        ]);
    }

    public function publish(Request $request): JsonResponse
    {
        Gate::authorize('publish', TimetableEntry::class);

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'teacher_profile_id' => ['nullable', 'integer', 'exists:teacher_profiles,id'],
            'entry_ids' => ['nullable', 'array'],
            'entry_ids.*' => ['integer', 'exists:timetable_entries,id'],
        ]);

        $outcome = $this->service->publishEntries($validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => sprintf('Published %d timetable slot(s) cleanly.', $outcome['published_count']),
            'data' => $outcome,
        ]);
    }

    public function unpublish(Request $request): JsonResponse
    {
        Gate::authorize('publish', TimetableEntry::class);

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'teacher_profile_id' => ['nullable', 'integer', 'exists:teacher_profiles,id'],
            'entry_ids' => ['nullable', 'array'],
            'entry_ids.*' => ['integer', 'exists:timetable_entries,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $outcome = $this->service->unpublishEntries($validated, $request->user(), (string) $validated['reason']);

        return response()->json([
            'success' => true,
            'message' => sprintf('Moved %d published timetable slot(s) back to draft.', $outcome['unpublished_count']),
            'data' => $outcome,
        ]);
    }

    public function archive(Request $request): JsonResponse
    {
        Gate::authorize('publish', TimetableEntry::class);

        $validated = $request->validate([
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'class_group_id' => ['nullable', 'integer', 'exists:classes,id'],
            'program_id' => ['nullable', 'integer', 'exists:programs,id'],
            'teacher_profile_id' => ['nullable', 'integer', 'exists:teacher_profiles,id'],
            'entry_ids' => ['nullable', 'array'],
            'entry_ids.*' => ['integer', 'exists:timetable_entries,id'],
        ]);

        $outcome = $this->service->archiveEntries($validated, $request->user());

        return response()->json([
            'success' => true,
            'message' => sprintf('Archived %d timetable slot(s).', $outcome['archived_count']),
            'data' => $outcome,
        ]);
    }

    public function availabilitiesIndex(Request $request): JsonResponse
    {
        $user = $request->user();
        $isManager = $user->isSuperAdmin() || $user->hasAnyPermission(['timetable.manage', 'teacher_assignments.manage']);

        if (! $isManager && ! $user->hasRole('teacher')) {
            abort(403, 'Unauthorized to view teacher availability windows.');
        }

        $query = TeacherAvailability::with([
            'teacherProfile:id,employee_number,first_name,last_name,status',
            'semester:id,code,name',
            'academicYear:id,code,name',
        ]);

        if (! $isManager) {
            if (! $user->teacherProfile) {
                return response()->json(['data' => []]);
            }
            $query->where('teacher_profile_id', $user->teacherProfile->id);
        } elseif ($request->filled('teacher_profile_id')) {
            $query->where('teacher_profile_id', (int) $request->input('teacher_profile_id'));
        }

        if ($request->filled('semester_id')) {
            $semId = (int) $request->input('semester_id');
            $query->where(fn ($q) => $q->whereNull('semester_id')->orWhere('semester_id', $semId));
        }

        return response()->json([
            'data' => $query->orderBy('day_of_week')->orderBy('start_time')->get(),
        ]);
    }

    public function storeAvailability(Request $request): JsonResponse
    {
        $user = $request->user();
        $targetTeacherId = $request->filled('teacher_profile_id')
            ? (int) $request->input('teacher_profile_id')
            : ($user->teacherProfile?->id ?? 0);

        Gate::authorize('manageAvailability', [TimetableEntry::class, $targetTeacherId]);

        $validated = $request->validate([
            'teacher_profile_id' => ['nullable', 'integer', Rule::exists('teacher_profiles', 'id')->whereNull('deleted_at')],
            'academic_year_id' => ['nullable', 'integer', 'exists:academic_years,id'],
            'semester_id' => ['nullable', 'integer', 'exists:semesters,id'],
            'day_of_week' => ['required', 'integer', 'between:1,7'],
            'start_time' => ['required', 'string', 'max:8'],
            'end_time' => ['required', 'string', 'max:8'],
            'availability_type' => ['nullable', 'string', 'in:unavailable,preferred'],
            'reason' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $validated['teacher_profile_id'] = $targetTeacherId;
        if ($validated['teacher_profile_id'] <= 0) {
            abort(422, 'Valid teacher profile is required.');
        }

        $record = $this->service->createAvailability($validated, $user);

        return response()->json([
            'success' => true,
            'message' => 'Teacher availability window saved.',
            'data' => $record,
        ], 201);
    }

    public function destroyAvailability(Request $request, TeacherAvailability $availability): JsonResponse
    {
        Gate::authorize('manageAvailability', [TimetableEntry::class, (int) $availability->teacher_profile_id]);

        $availability->delete();

        return response()->json(null, 204);
    }
}
