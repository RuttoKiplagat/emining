<?php

namespace App\Http\Controllers;

use App\Models\Intake;
use App\Http\Requests\StoreIntakeRequest;
use App\Http\Requests\UpdateIntakeRequest;
use App\Http\Resources\IntakeResource;
use Illuminate\Http\Request;

class IntakeController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Intake::class);
        return IntakeResource::collection(Intake::paginate());
    }

    public function store(StoreIntakeRequest $request)
    {
        $this->authorize('create', Intake::class);
        $intake = Intake::create($request->validated());
        return new IntakeResource($intake);
    }

    public function show(Intake $intake)
    {
        $this->authorize('view', $intake);
        return new IntakeResource($intake);
    }

    public function update(UpdateIntakeRequest $request, Intake $intake)
    {
        $this->authorize('update', $intake);
        $intake->update($request->validated());
        return new IntakeResource($intake);
    }

    public function destroy(Intake $intake)
    {
        $this->authorize('delete', $intake);
        $intake->delete();
        return response()->json(['message' => 'Intake deleted successfully']);
    }
}