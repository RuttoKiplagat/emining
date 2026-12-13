<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreUnitRequest;
use App\Http\Requests\SyncUnitProgramsRequest;
use App\Http\Requests\UpdateUnitRequest;
use App\Http\Requests\UpdateUnitStatusRequest;
use App\Http\Resources\UnitResource;
use App\Models\Unit;
use App\Services\UnitService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class UnitController extends Controller
{
    public function __construct(protected UnitService $unitService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Unit::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,active,inactive'],
            'type' => ['nullable', 'string', 'in:Core,Elective'],
            'is_active' => ['nullable'],
            'all' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->unitService->list($validated);

        return UnitResource::collection($result['items'])
            ->additional(['stats' => $result['stats']]);
    }

    public function store(StoreUnitRequest $request): JsonResponse
    {
        $this->authorize('create', Unit::class);

        $unit = $this->unitService->create($request->validated());

        return (new UnitResource($unit))
            ->additional(['message' => 'Academic unit created successfully'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Unit $unit): UnitResource
    {
        $this->authorize('view', $unit);

        $detailed = $this->unitService->loadDetails($unit);

        return new UnitResource($detailed);
    }

    public function update(UpdateUnitRequest $request, Unit $unit): UnitResource
    {
        $this->authorize('update', $unit);

        $updated = $this->unitService->update($unit, $request->validated());

        return (new UnitResource($updated))
            ->additional(['message' => 'Academic unit updated successfully']);
    }

    public function updateStatus(UpdateUnitStatusRequest $request, Unit $unit): UnitResource
    {
        $this->authorize('update', $unit);

        $isActive = (bool) $request->validated('is_active');
        $updated = $this->unitService->setActiveStatus($unit, $isActive);

        return (new UnitResource($updated))
            ->additional([
                'message' => $isActive
                    ? 'Academic unit activated successfully'
                    : 'Academic unit deactivated successfully',
            ]);
    }

    public function syncPrograms(SyncUnitProgramsRequest $request, Unit $unit): UnitResource
    {
        $this->authorize('update', $unit);

        $updated = $this->unitService->syncPrograms($unit, $request->validated());

        return (new UnitResource($updated))
            ->additional(['message' => 'Program associations updated successfully']);
    }

    public function destroy(Unit $unit): JsonResponse
    {
        $this->authorize('delete', $unit);

        $dependency = $this->unitService->checkDeletionDependencies($unit);
        if ($dependency['blocked']) {
            return response()->json([
                'message' => $dependency['reason'],
                'errors' => ['unit' => [$dependency['field_error']]],
            ], 422);
        }

        $this->unitService->delete($unit);

        return response()->json([
            'success' => true,
            'message' => 'Academic unit deleted successfully',
        ]);
    }
}
