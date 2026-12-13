<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Requests\UpdateDepartmentStatusRequest;
use App\Http\Resources\DepartmentResource;
use App\Models\Department;
use App\Services\DepartmentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DepartmentController extends Controller
{
    public function __construct(protected DepartmentService $departmentService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Department::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', 'string', 'in:all,active,inactive'],
            'is_active' => ['nullable'],
            'all' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->departmentService->list($validated);

        return DepartmentResource::collection($result['items'])
            ->additional(['stats' => $result['stats']]);
    }

    public function store(StoreDepartmentRequest $request): JsonResponse
    {
        $this->authorize('create', Department::class);

        $department = $this->departmentService->create($request->validated());

        return (new DepartmentResource($department))
            ->additional(['message' => 'Department created successfully'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Department $department): DepartmentResource
    {
        $this->authorize('view', $department);

        $detailed = $this->departmentService->loadDetails($department);

        return new DepartmentResource($detailed);
    }

    public function update(UpdateDepartmentRequest $request, Department $department): DepartmentResource
    {
        $this->authorize('update', $department);

        $updated = $this->departmentService->update($department, $request->validated());

        return (new DepartmentResource($updated))
            ->additional(['message' => 'Department updated successfully']);
    }

    public function updateStatus(UpdateDepartmentStatusRequest $request, Department $department): DepartmentResource
    {
        $this->authorize('update', $department);

        $isActive = (bool) $request->validated('is_active');
        $updated = $this->departmentService->setActiveStatus($department, $isActive);

        return (new DepartmentResource($updated))
            ->additional([
                'message' => $isActive
                    ? 'Department activated successfully'
                    : 'Department deactivated successfully',
            ]);
    }

    public function destroy(Department $department): JsonResponse
    {
        $this->authorize('delete', $department);

        $dependency = $this->departmentService->checkDeletionDependencies($department);
        if ($dependency['blocked']) {
            return response()->json([
                'message' => $dependency['reason'],
                'errors' => ['department' => [$dependency['field_error']]],
            ], 422);
        }

        $this->departmentService->delete($department);

        return response()->json([
            'success' => true,
            'message' => 'Department deleted successfully',
        ]);
    }
}
