<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreIntakeRequest;
use App\Http\Requests\UpdateIntakeRequest;
use App\Http\Resources\IntakeResource;
use App\Models\ClassGroup;
use App\Models\Intake;
use App\Models\StudentEnrollment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class IntakeController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Intake::class);

        $query = Intake::query()
            ->with('academicYear')
            ->withCount(['studentProfiles', 'admissionApplications']);

        if ($search = $request->query('search')) {
            $query->where('name', 'like', "%{$search}%");
        }

        if ($academicYearId = $request->query('academic_year_id')) {
            $query->where('academic_year_id', $academicYearId);
        }

        if ($request->boolean('all')) {
            return IntakeResource::collection($query->orderByDesc('start_date')->get());
        }

        $perPage = max(1, min(100, (int) $request->query('per_page', 15)));

        return IntakeResource::collection($query->orderByDesc('start_date')->paginate($perPage));
    }

    public function store(StoreIntakeRequest $request)
    {
        $this->authorize('create', Intake::class);

        $intake = DB::transaction(function () use ($request) {
            return Intake::create($request->validated());
        });

        $intake->load(['academicYear'])->loadCount(['studentProfiles', 'admissionApplications']);

        return new IntakeResource($intake);
    }

    public function show(Intake $intake)
    {
        $this->authorize('view', $intake);
        $intake->load(['academicYear'])->loadCount(['studentProfiles', 'admissionApplications']);

        return new IntakeResource($intake);
    }

    public function update(UpdateIntakeRequest $request, Intake $intake)
    {
        $this->authorize('update', $intake);

        DB::transaction(function () use ($request, $intake) {
            $intake->update($request->validated());
        });

        $intake->load(['academicYear'])->loadCount(['studentProfiles', 'admissionApplications']);

        return new IntakeResource($intake);
    }

    public function destroy(Intake $intake)
    {
        $this->authorize('delete', $intake);

        $errorPayload = DB::transaction(function () use ($intake) {
            $locked = Intake::whereKey($intake->id)->lockForUpdate()->firstOrFail();

            if ($locked->studentProfiles()->exists()) {
                return [
                    'message' => 'Cannot delete intake: it has enrolled students. Please reassign or remove students first.',
                    'errors' => ['intake' => ['Cannot delete intake with enrolled students.']],
                ];
            }

            if ($locked->admissionApplications()->exists()) {
                return [
                    'message' => 'Cannot delete intake: it has associated admission applications.',
                    'errors' => ['intake' => ['Cannot delete intake with associated admission applications.']],
                ];
            }

            if ($locked->feeStructures()->exists()) {
                return [
                    'message' => 'Cannot delete intake: it has associated fee structures.',
                    'errors' => ['intake' => ['Cannot delete intake with fee structures.']],
                ];
            }

            if (StudentEnrollment::where('intake_id', $locked->id)->exists() || ClassGroup::where('intake_id', $locked->id)->exists()) {
                return [
                    'message' => 'Cannot delete intake: it is referenced by student enrollments or class cohorts.',
                    'errors' => ['intake' => ['Cannot delete intake referenced by enrollments or class cohorts.']],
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
            'message' => 'Intake deleted successfully',
        ]);
    }
}
