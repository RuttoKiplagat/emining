<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DepartmentController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Department::class);

        $query = Department::query()->withCount(['programs', 'units']);

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->boolean('all')) {
            return DepartmentResource::collection($query->orderBy('name')->get());
        }

        $perPage = (int) $request->query('per_page', 15);
        return DepartmentResource::collection($query->latest()->paginate($perPage));
    }

    public function store(StoreDepartmentRequest $request)
    {
        $this->authorize('create', Department::class);

        $department = DB::transaction(function () use ($request) {
            return Department::create($request->validated());
        });

        $department->loadCount(['programs', 'units']);
        return new DepartmentResource($department);
    }

    public function show(Department $department)
    {
        $this->authorize('view', $department);
        $department->loadCount(['programs', 'units']);
        return new DepartmentResource($department);
    }

    public function update(UpdateDepartmentRequest $request, Department $department)
    {
        $this->authorize('update', $department);

        DB::transaction(function () use ($request, $department) {
            $department->update($request->validated());
        });

        $department->loadCount(['programs', 'units']);
        return new DepartmentResource($department);
    }

    public function destroy(Department $department)
    {
        $this->authorize('delete', $department);

        // Safeguard: prevent deletion if dependent records exist
        if ($department->programs()->exists()) {
            return response()->json([
                'message' => 'Cannot delete department: it has active programs associated with it. Please reassign or remove programs first.',
                'errors' => ['department' => ['Cannot delete department with associated programs.']]
            ], 422);
        }

        if ($department->units()->exists()) {
            return response()->json([
                'message' => 'Cannot delete department: it has active units associated with it. Please reassign or remove units first.',
                'errors' => ['department' => ['Cannot delete department with associated units.']]
            ], 422);
        }

        DB::transaction(function () use ($department) {
            $department->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Department deleted successfully'
        ]);
    }
}