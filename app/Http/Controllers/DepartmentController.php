<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Http\Resources\DepartmentResource;
use Illuminate\Http\Request;

class DepartmentController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Department::class);
        return DepartmentResource::collection(Department::paginate());
    }

    public function store(StoreDepartmentRequest $request)
    {
        $this->authorize('create', Department::class);
        $department = Department::create($request->validated());
        return new DepartmentResource($department);
    }

    public function show(Department $department)
    {
        $this->authorize('view', $department);
        return new DepartmentResource($department);
    }

    public function update(UpdateDepartmentRequest $request, Department $department)
    {
        $this->authorize('update', $department);
        $department->update($request->validated());
        return new DepartmentResource($department);
    }

    public function destroy(Department $department)
    {
        $this->authorize('delete', $department);
        $department->delete();
        return response()->json(['message' => 'Department deleted successfully']);
    }
}