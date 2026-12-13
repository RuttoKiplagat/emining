<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAcademicYearRequest;
use App\Http\Requests\UpdateAcademicYearRequest;
use App\Http\Resources\AcademicYearResource;
use App\Models\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AcademicYearController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', AcademicYear::class);

        $query = AcademicYear::query()->withCount(['semesters', 'intakes']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('all')) {
            return AcademicYearResource::collection($query->orderByDesc('start_date')->get());
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 15)));

        return AcademicYearResource::collection($query->orderByDesc('start_date')->paginate($perPage));
    }

    public function store(StoreAcademicYearRequest $request)
    {
        $this->authorize('create', AcademicYear::class);

        $validated = $request->validated();

        $academicYear = DB::transaction(function () use ($validated) {
            if (! empty($validated['is_current'])) {
                AcademicYear::where('is_current', true)->update(['is_current' => false]);
            }

            return AcademicYear::create($validated);
        });

        $academicYear->loadCount(['semesters', 'intakes']);

        return new AcademicYearResource($academicYear);
    }

    public function show(AcademicYear $academicYear)
    {
        $this->authorize('view', $academicYear);
        $academicYear->loadCount(['semesters', 'intakes']);

        return new AcademicYearResource($academicYear);
    }

    public function update(UpdateAcademicYearRequest $request, AcademicYear $academicYear)
    {
        $this->authorize('update', $academicYear);

        $validated = $request->validated();

        DB::transaction(function () use ($academicYear, $validated) {
            if (! empty($validated['is_current'])) {
                AcademicYear::where('id', '!=', $academicYear->id)
                    ->where('is_current', true)
                    ->update(['is_current' => false]);
            }
            $academicYear->update($validated);
        });

        $academicYear->loadCount(['semesters', 'intakes']);

        return new AcademicYearResource($academicYear);
    }

    public function destroy(AcademicYear $academicYear)
    {
        $this->authorize('delete', $academicYear);

        $errorPayload = DB::transaction(function () use ($academicYear) {
            $locked = AcademicYear::whereKey($academicYear->id)->lockForUpdate()->firstOrFail();

            if ($locked->semesters()->exists()) {
                return [
                    'message' => 'Cannot delete academic year: it has associated semesters. Please remove or reassign semesters first.',
                    'errors' => ['academic_year' => ['Cannot delete academic year with associated semesters.']],
                ];
            }

            if ($locked->intakes()->exists()) {
                return [
                    'message' => 'Cannot delete academic year: it has associated intakes. Please remove or reassign intakes first.',
                    'errors' => ['academic_year' => ['Cannot delete academic year with associated intakes.']],
                ];
            }

            if ($locked->feeStructures()->exists() || $locked->invoices()->exists()) {
                return [
                    'message' => 'Cannot delete academic year: it has associated fee structures or invoices.',
                    'errors' => ['academic_year' => ['Cannot delete academic year with financial records.']],
                ];
            }

            if (
                \App\Models\StudentEnrollment::where('academic_year_id', $locked->id)->exists()
                || \App\Models\ClassGroup::where('academic_year_id', $locked->id)->exists()
                || \App\Models\ExamPeriod::where('academic_year_id', $locked->id)->exists()
                || \App\Models\UnitRegistration::where('academic_year_id', $locked->id)->exists()
            ) {
                return [
                    'message' => 'Cannot delete academic year: it is referenced by enrollments, classes, registrations, or examination periods.',
                    'errors' => ['academic_year' => ['Cannot delete academic year with linked academic records.']],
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
            'message' => 'Academic year deleted successfully',
        ]);
    }
}
