<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Http\Requests\StoreProgramRequest;
use App\Http\Requests\UpdateProgramRequest;
use App\Http\Resources\ProgramResource;
use Illuminate\Http\Request;

class ProgramController extends Controller
{
    public function index()
    {
        $this->authorize('viewAny', Program::class);
        return ProgramResource::collection(Program::paginate());
    }

    public function store(StoreProgramRequest $request)
    {
        $this->authorize('create', Program::class);
        $program = Program::create($request->validated());
        return new ProgramResource($program);
    }

    public function show(Program $program)
    {
        $this->authorize('view', $program);
        return new ProgramResource($program);
    }

    public function update(UpdateProgramRequest $request, Program $program)
    {
        $this->authorize('update', $program);
        $program->update($request->validated());
        return new ProgramResource($program);
    }

    public function destroy(Program $program)
    {
        $this->authorize('delete', $program);
        $program->delete();
        return response()->json(['message' => 'Program deleted successfully']);
    }
}