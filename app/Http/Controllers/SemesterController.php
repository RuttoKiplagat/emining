<?php

namespace App\Http\Controllers;

use App\Models\Semester;
use App\Http\Requests\StoreSemesterRequest;
use App\Http\Requests\UpdateSemesterRequest;
use App\Http\Resources\SemesterResource;
use Illuminate\Http\Request;

class SemesterController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Semester::class);
        return SemesterResource::collection(Semester::paginate());
    }

    public function store(StoreSemesterRequest $request)
    {
        $this->authorize('create', Semester::class);
        $semester = Semester::create($request->validated());
        return new SemesterResource($semester);
    }

    public function show(Semester $semester)
    {
        $this->authorize('view', $semester);
        return new SemesterResource($semester);
    }

    public function update(UpdateSemesterRequest $request, Semester $semester)
    {
        $this->authorize('update', $semester);
        $semester->update($request->validated());
        return new SemesterResource($semester);
    }

    public function destroy(Semester $semester)
    {
        $this->authorize('delete', $semester);
        $semester->delete();
        return response()->json(['message' => 'Semester deleted successfully']);
    }
}