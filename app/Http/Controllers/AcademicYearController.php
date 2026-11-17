<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Http\Requests\StoreAcademicYearRequest;
use App\Http\Requests\UpdateAcademicYearRequest;
use App\Http\Resources\AcademicYearResource;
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

        $perPage = (int) $request->query('per_page', 15);
        return AcademicYearResource::collection($query->orderByDesc('start_date')->paginate($perPage));
    }

    public function store(StoreAcademicYearRequest $request)
    {
        $this->authorize('create', AcademicYear::class);

        $validated = $request->validated();

        $academicYear = DB::transaction(function () use ($validated) {
            if (!empty($validated['is_current'])) {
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

        DB::transaction(function () use ($request, $academicYear, $validated) {
            if (!empty($validated['is_current'])) {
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

        if ($academicYear->semesters()->exists()) {
            return response()->json([
                'message' => 'Cannot delete academic year: it has associated semesters. Please remove or reassign semesters first.',
                'errors' => ['academic_year' => ['Cannot delete academic year with associated semesters.']]
            ], 422);
        }

        if ($academicYear->intakes()->exists()) {
            return response()->json([
                'message' => 'Cannot delete academic year: it has associated intakes. Please remove or reassign intakes first.',
                'errors' => ['academic_year' => ['Cannot delete academic year with associated intakes.']]
            ], 422);
        }

        DB::transaction(function () use ($academicYear) {
            $academicYear->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Academic year deleted successfully'
        ]);
    }
}