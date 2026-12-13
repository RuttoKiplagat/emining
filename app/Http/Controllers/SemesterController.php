<?php

namespace App\Http\Controllers;

use App\Models\Semester;
use App\Http\Requests\StoreSemesterRequest;
use App\Http\Requests\UpdateSemesterRequest;
use App\Http\Resources\SemesterResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SemesterController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Semester::class);

        $query = Semester::query()
            ->with('academicYear')
            ->withCount(['classes', 'unitRegistrations']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                  ->orWhere('name', 'like', "%{$search}%");
            });
        }

        if ($academicYearId = $request->query('academic_year_id')) {
            $query->where('academic_year_id', $academicYearId);
        }

        if ($request->boolean('all')) {
            return SemesterResource::collection($query->orderByDesc('start_date')->get());
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 15)));
        return SemesterResource::collection($query->orderByDesc('start_date')->paginate($perPage));
    }

    public function store(StoreSemesterRequest $request)
    {
        $this->authorize('create', Semester::class);

        $validated = $request->validated();

        $semester = DB::transaction(function () use ($validated) {
            if (!empty($validated['is_current'])) {
                Semester::where('is_current', true)->update(['is_current' => false]);
            }
            return Semester::create($validated);
        });

        $semester->load(['academicYear'])->loadCount(['classes', 'unitRegistrations']);
        return new SemesterResource($semester);
    }

    public function show(Semester $semester)
    {
        $this->authorize('view', $semester);
        $semester->load(['academicYear'])->loadCount(['classes', 'unitRegistrations']);
        return new SemesterResource($semester);
    }

    public function update(UpdateSemesterRequest $request, Semester $semester)
    {
        $this->authorize('update', $semester);

        $validated = $request->validated();

        DB::transaction(function () use ($request, $semester, $validated) {
            if (!empty($validated['is_current'])) {
                Semester::where('id', '!=', $semester->id)
                    ->where('is_current', true)
                    ->update(['is_current' => false]);
            }
            $semester->update($validated);
        });

        $semester->load(['academicYear'])->loadCount(['classes', 'unitRegistrations']);
        return new SemesterResource($semester);
    }

    public function destroy(Semester $semester)
    {
        $this->authorize('delete', $semester);

        $errorPayload = DB::transaction(function () use ($semester) {
            $locked = Semester::whereKey($semester->id)->lockForUpdate()->firstOrFail();

            if ($locked->classes()->exists()) {
                return [
                    'message' => 'Cannot delete semester: it has associated classes. Please remove or reassign classes first.',
                    'errors' => ['semester' => ['Cannot delete semester with associated classes.']],
                ];
            }

            if ($locked->unitRegistrations()->exists()) {
                return [
                    'message' => 'Cannot delete semester: it has associated unit registrations. Please remove or reassign registrations first.',
                    'errors' => ['semester' => ['Cannot delete semester with associated unit registrations.']],
                ];
            }

            if ($locked->feeStructures()->exists() || $locked->invoices()->exists()) {
                return [
                    'message' => 'Cannot delete semester: it has associated fee structures or invoices.',
                    'errors' => ['semester' => ['Cannot delete semester with financial records.']],
                ];
            }

            if (
                \App\Models\ExamPeriod::where('semester_id', $locked->id)->exists()
                || \App\Models\StudentUnitResult::where('semester_id', $locked->id)->exists()
                || \App\Models\StudentSemesterSummary::where('semester_id', $locked->id)->exists()
                || \App\Models\TeacherAssignment::where('semester_id', $locked->id)->exists()
            ) {
                return [
                    'message' => 'Cannot delete semester: it is referenced by teaching assignments, examinations, or student results.',
                    'errors' => ['semester' => ['Cannot delete semester with linked academic records.']],
                ];
            }

            $locked->delete();

            return null;
        });

        if ($errorPayload !== null) {
            return response()->json($errorPayload, 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Semester deleted successfully',
        ]);
    }
}