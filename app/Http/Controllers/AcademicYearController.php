<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Http\Requests\StoreAcademicYearRequest;
use App\Http\Requests\UpdateAcademicYearRequest;
use App\Http\Resources\AcademicYearResource;
use Illuminate\Http\Request;

class AcademicYearController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', AcademicYear::class);
        return AcademicYearResource::collection(AcademicYear::paginate());
    }

    public function store(StoreAcademicYearRequest $request)
    {
        $this->authorize('create', AcademicYear::class);
        $academicYear = AcademicYear::create($request->validated());
        return new AcademicYearResource($academicYear);
    }

    public function show(AcademicYear $academicYear)
    {
        $this->authorize('view', $academicYear);
        return new AcademicYearResource($academicYear);
    }

    public function update(UpdateAcademicYearRequest $request, AcademicYear $academicYear)
    {
        $this->authorize('update', $academicYear);
        $academicYear->update($request->validated());
        return new AcademicYearResource($academicYear);
    }

    public function destroy(AcademicYear $academicYear)
    {
        $this->authorize('delete', $academicYear);
        $academicYear->delete();
        return response()->json(['message' => 'AcademicYear deleted successfully']);
    }
}