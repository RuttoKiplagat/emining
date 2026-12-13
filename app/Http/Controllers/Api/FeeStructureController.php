<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreFeeStructureRequest;
use App\Http\Requests\UpdateFeeStructureRequest;
use App\Http\Requests\UpdateFeeStructureStatusRequest;
use App\Http\Resources\FeeStructureResource;
use App\Models\FeeStructure;
use App\Services\FeeStructureService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FeeStructureController extends Controller
{
    public function __construct(private FeeStructureService $feeStructureService) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', FeeStructure::class);

        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'program_id' => ['nullable'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'intake_id' => ['nullable', 'integer', 'min:1'],
            'type' => ['nullable', 'string', 'max:40'],
            'is_active' => ['nullable'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $this->feeStructureService->list($validated);

        $paginator = $result['items'];

        return response()->json([
            'data' => FeeStructureResource::collection($paginator->getCollection())->resolve(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
            'stats' => $result['stats'],
            'currency' => $result['currency'],
        ]);
    }

    public function lookups(Request $request): JsonResponse
    {
        $this->authorize('viewAny', FeeStructure::class);

        return response()->json($this->feeStructureService->getLookups());
    }

    public function store(StoreFeeStructureRequest $request): JsonResponse
    {
        $this->authorize('create', FeeStructure::class);

        $fee = $this->feeStructureService->create($request->validated(), $request->user());

        return response()->json([
            'message' => 'Fee structure created successfully.',
            'data' => FeeStructureResource::make($fee)->resolve(),
        ], 201);
    }

    public function show(FeeStructure $feeStructure): JsonResponse
    {
        $this->authorize('view', $feeStructure);

        $feeStructure->load([
            'program:id,department_id,code,name,level,is_active',
            'academicYear:id,code,name,is_current,is_active',
            'semester:id,academic_year_id,code,name,is_current,is_active',
            'intake:id,academic_year_id,name,is_active',
            'creator:id,name,username',
            'updater:id,name,username',
        ])->loadCount('invoices');

        return response()->json([
            'data' => FeeStructureResource::make($feeStructure)->resolve(),
        ]);
    }

    public function update(UpdateFeeStructureRequest $request, FeeStructure $feeStructure): JsonResponse
    {
        $this->authorize('update', $feeStructure);

        $updated = $this->feeStructureService->update($feeStructure, $request->validated(), $request->user());

        return response()->json([
            'message' => 'Fee structure updated successfully.',
            'data' => FeeStructureResource::make($updated)->resolve(),
        ]);
    }

    public function updateStatus(UpdateFeeStructureStatusRequest $request, FeeStructure $feeStructure): JsonResponse
    {
        $this->authorize('updateStatus', $feeStructure);

        $validated = $request->validated();
        $updated = $this->feeStructureService->updateStatus(
            $feeStructure,
            (bool) $validated['is_active'],
            $request->user(),
            $validated['reason'] ?? null
        );

        return response()->json([
            'message' => 'Fee structure status updated successfully.',
            'data' => FeeStructureResource::make($updated)->resolve(),
        ]);
    }

    public function destroy(Request $request, FeeStructure $feeStructure): JsonResponse
    {
        $this->authorize('delete', $feeStructure);

        $this->feeStructureService->delete($feeStructure, $request->user());

        return response()->json([
            'message' => 'Fee structure deleted successfully.',
        ]);
    }
}
