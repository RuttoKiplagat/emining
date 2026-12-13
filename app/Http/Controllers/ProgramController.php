<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\StoreProgramRequest;
use App\Http\Requests\UpdateProgramRequest;
use App\Http\Requests\UpdateProgramStatusRequest;
use App\Http\Resources\ProgramResource;
use App\Models\Program;
use App\Services\ProgramService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProgramController extends Controller
{
    public function __construct(protected ProgramService $programService) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Program::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:255'],
            'department_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:all,active,inactive'],
            'is_active' => ['nullable'],
            'level' => ['nullable', 'string', 'max:100'],
            'all' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $result = $this->programService->list($validated);

        return ProgramResource::collection($result['items'])
            ->additional(['stats' => $result['stats']]);
    }

    public function store(StoreProgramRequest $request): JsonResponse
    {
        $this->authorize('create', Program::class);

        $program = $this->programService->create($request->validated());

        return (new ProgramResource($program))
            ->additional(['message' => 'Program created successfully'])
            ->response()
            ->setStatusCode(201);
    }

    public function show(Program $program): ProgramResource
    {
        $this->authorize('view', $program);

        $detailed = $this->programService->loadDetails($program);

        return new ProgramResource($detailed);
    }

    public function update(UpdateProgramRequest $request, Program $program): ProgramResource
    {
        $this->authorize('update', $program);

        $updated = $this->programService->update($program, $request->validated());

        return (new ProgramResource($updated))
            ->additional(['message' => 'Program updated successfully']);
    }

    public function updateStatus(UpdateProgramStatusRequest $request, Program $program): ProgramResource
    {
        $this->authorize('update', $program);

        $isActive = (bool) $request->validated('is_active');
        $updated = $this->programService->setActiveStatus($program, $isActive);

        return (new ProgramResource($updated))
            ->additional([
                'message' => $isActive
                    ? 'Program activated successfully'
                    : 'Program deactivated successfully',
            ]);
    }

    public function destroy(Program $program): JsonResponse
    {
        $this->authorize('delete', $program);

        $dependency = $this->programService->checkDeletionDependencies($program);
        if ($dependency['blocked']) {
            return response()->json([
                'message' => $dependency['reason'],
                'errors' => ['program' => [$dependency['field_error']]],
            ], 422);
        }

        $this->programService->delete($program);

        return response()->json([
            'success' => true,
            'message' => 'Program deleted successfully',
        ]);
    }
}
