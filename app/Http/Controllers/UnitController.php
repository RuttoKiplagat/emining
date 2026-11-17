<?php

namespace App\Http\Controllers;

use App\Models\Unit;
use App\Http\Requests\StoreUnitRequest;
use App\Http\Requests\UpdateUnitRequest;
use App\Http\Resources\UnitResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class UnitController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Unit::class);

        $query = Unit::query()->with('department');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('type', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($deptId = $request->query('department_id')) {
            $query->where('department_id', $deptId);
        }

        if ($request->boolean('all')) {
            return UnitResource::collection($query->orderBy('name')->get());
        }

        $perPage = (int) $request->query('per_page', 15);
        return UnitResource::collection($query->latest()->paginate($perPage));
    }

    public function store(StoreUnitRequest $request)
    {
        $this->authorize('create', Unit::class);

        $unit = DB::transaction(function () use ($request) {
            return Unit::create($request->validated());
        });

        $unit->load('department');
        return new UnitResource($unit);
    }

    public function show(Unit $unit)
    {
        $this->authorize('view', $unit);
        $unit->load('department');
        return new UnitResource($unit);
    }

    public function update(UpdateUnitRequest $request, Unit $unit)
    {
        $this->authorize('update', $unit);

        DB::transaction(function () use ($request, $unit) {
            $unit->update($request->validated());
        });

        $unit->load('department');
        return new UnitResource($unit);
    }

    public function destroy(Unit $unit)
    {
        $this->authorize('delete', $unit);

        // Safeguard: prevent deletion if dependent registrations or teacher assignments exist
        if ($unit->registrationItems()->exists()) {
            return response()->json([
                'message' => 'Cannot delete unit: student registrations exist for this unit. Please remove student registrations first.',
                'errors' => ['unit' => ['Cannot delete unit with student registrations.']]
            ], 422);
        }

        if ($unit->teacherAssignments()->exists()) {
            return response()->json([
                'message' => 'Cannot delete unit: teachers are currently assigned to teach this unit. Please remove assignments first.',
                'errors' => ['unit' => ['Cannot delete unit with teacher assignments.']]
            ], 422);
        }

        DB::transaction(function () use ($unit) {
            $unit->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Unit deleted successfully'
        ]);
    }
}