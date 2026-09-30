<?php

namespace App\Http\Controllers;

use App\Models\Unit;
use App\Http\Requests\StoreUnitRequest;
use App\Http\Requests\UpdateUnitRequest;
use App\Http\Resources\UnitResource;
use Illuminate\Http\Request;

class UnitController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Unit::class);
        return UnitResource::collection(Unit::paginate());
    }

    public function store(StoreUnitRequest $request)
    {
        $this->authorize('create', Unit::class);
        $unit = Unit::create($request->validated());
        return new UnitResource($unit);
    }

    public function show(Unit $unit)
    {
        $this->authorize('view', $unit);
        return new UnitResource($unit);
    }

    public function update(UpdateUnitRequest $request, Unit $unit)
    {
        $this->authorize('update', $unit);
        $unit->update($request->validated());
        return new UnitResource($unit);
    }

    public function destroy(Unit $unit)
    {
        $this->authorize('delete', $unit);
        $unit->delete();
        return response()->json(['message' => 'Unit deleted successfully']);
    }
}