<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\ExamPeriodStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreExamPeriodRequest;
use App\Http\Requests\UpdateExamPeriodRequest;
use App\Http\Resources\ExamPeriodResource;
use App\Models\ExamPeriod;
use App\Services\ExaminationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExamPeriodController extends Controller
{
    public function __construct(protected ExaminationService $examService) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', ExamPeriod::class);

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'academic_year_id' => ['nullable', 'integer', 'min:1'],
            'semester_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'max:40'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'all' => ['nullable', 'boolean'],
        ]);

        $query = ExamPeriod::query()
            ->with(['academicYear:id,code,name,is_active', 'semester:id,academic_year_id,code,name,is_active', 'creator:id,name,username'])
            ->withCount('papers');

        if (! empty($filters['academic_year_id'])) {
            $query->where('academic_year_id', (int) $filters['academic_year_id']);
        }
        if (! empty($filters['semester_id'])) {
            $query->where('semester_id', (int) $filters['semester_id']);
        }
        if (! empty($filters['status']) && $filters['status'] !== 'all') {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('description', 'like', "%{$term}%");
            });
        }

        $query->orderByDesc('start_date')->orderByDesc('id');

        if ($request->boolean('all')) {
            $items = $query->get();

            return response()->json([
                'success' => true,
                'data' => ExamPeriodResource::collection($items)->resolve($request),
            ]);
        }

        if ($request->has('page') || $request->has('per_page')) {
            $perPage = max(1, min(100, (int) ($filters['per_page'] ?? 20)));
            $paginator = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => ExamPeriodResource::collection($paginator->items())->resolve($request),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                    'from' => $paginator->firstItem(),
                    'to' => $paginator->lastItem(),
                ],
            ]);
        }

        $items = $query->get();

        return response()->json([
            'success' => true,
            'data' => ExamPeriodResource::collection($items)->resolve($request),
        ]);
    }

    public function store(StoreExamPeriodRequest $request): JsonResponse
    {
        $period = $this->examService->createExamPeriod(
            $request->validated(),
            (int) $request->user()->id
        );

        return response()->json([
            'success' => true,
            'data' => ExamPeriodResource::make($period)->resolve($request),
            'message' => 'Exam period created successfully',
        ], 201);
    }

    public function show(Request $request, ExamPeriod $examPeriod): JsonResponse
    {
        Gate::authorize('view', $examPeriod);

        $examPeriod->load(['academicYear:id,code,name,is_active', 'semester:id,academic_year_id,code,name,is_active', 'creator:id,name,username'])
            ->loadCount('papers');

        return response()->json([
            'success' => true,
            'data' => ExamPeriodResource::make($examPeriod)->resolve($request),
        ]);
    }

    public function update(UpdateExamPeriodRequest $request, ExamPeriod $examPeriod): JsonResponse
    {
        $overrideLock = (bool) $request->user()?->hasPermission('examination.override_lock');

        $updated = $this->examService->updateExamPeriod(
            $examPeriod,
            $request->validated(),
            (int) $request->user()->id,
            $overrideLock
        );

        return response()->json([
            'success' => true,
            'data' => ExamPeriodResource::make($updated)->resolve($request),
            'message' => 'Exam period updated successfully',
        ]);
    }

    public function transition(Request $request, ExamPeriod $examPeriod): JsonResponse
    {
        Gate::authorize('transition', $examPeriod);

        $validated = $request->validate([
            'status' => ['required', 'string', 'in:'.implode(',', array_column(ExamPeriodStatus::cases(), 'value'))],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $overrideLock = (bool) $request->user()?->hasPermission('examination.override_lock');

        $updated = $this->examService->transitionExamPeriod(
            $examPeriod,
            $validated['status'],
            (int) $request->user()->id,
            $validated['notes'] ?? null,
            $overrideLock
        );

        return response()->json([
            'success' => true,
            'data' => ExamPeriodResource::make($updated)->resolve($request),
            'message' => "Exam period status updated to {$updated->statusEnum()->label()}.",
        ]);
    }
}
