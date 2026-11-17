<?php

namespace App\Http\Controllers;

use App\Models\Intake;
use App\Http\Requests\StoreIntakeRequest;
use App\Http\Requests\UpdateIntakeRequest;
use App\Http\Resources\IntakeResource;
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

        $perPage = (int) $request->query('per_page', 15);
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

        if ($intake->studentProfiles()->exists()) {
            return response()->json([
                'message' => 'Cannot delete intake: it has enrolled students. Please reassign or remove students first.',
                'errors' => ['intake' => ['Cannot delete intake with enrolled students.']]
            ], 422);
        }

        if ($intake->admissionApplications()->exists()) {
            return response()->json([
                'message' => 'Cannot delete intake: it has associated admission applications.',
                'errors' => ['intake' => ['Cannot delete intake with associated admission applications.']]
            ], 422);
        }

        DB::transaction(function () use ($intake) {
            $intake->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Intake deleted successfully'
        ]);
    }
}