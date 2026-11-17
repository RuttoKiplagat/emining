<?php

namespace App\Http\Controllers;

use App\Models\Program;
use App\Http\Requests\StoreProgramRequest;
use App\Http\Requests\UpdateProgramRequest;
use App\Http\Resources\ProgramResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProgramController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Program::class);

        $query = Program::query()
            ->with('department')
            ->withCount('studentProfiles');

        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('code', 'like', "%{$search}%")
                  ->orWhere('level', 'like', "%{$search}%");
            });
        }

        if ($deptId = $request->query('department_id')) {
            $query->where('department_id', $deptId);
        }

        if ($request->boolean('all')) {
            return ProgramResource::collection($query->orderBy('name')->get());
        }

        $perPage = (int) $request->query('per_page', 15);
        return ProgramResource::collection($query->latest()->paginate($perPage));
    }

    public function store(StoreProgramRequest $request)
    {
        $this->authorize('create', Program::class);

        $program = DB::transaction(function () use ($request) {
            return Program::create($request->validated());
        });

        $program->load('department');
        $program->loadCount('studentProfiles');
        return new ProgramResource($program);
    }

    public function show(Program $program)
    {
        $this->authorize('view', $program);
        $program->load('department');
        $program->loadCount('studentProfiles');
        return new ProgramResource($program);
    }

    public function update(UpdateProgramRequest $request, Program $program)
    {
        $this->authorize('update', $program);

        DB::transaction(function () use ($request, $program) {
            $program->update($request->validated());
        });

        $program->load('department');
        $program->loadCount('studentProfiles');
        return new ProgramResource($program);
    }

    public function destroy(Program $program)
    {
        $this->authorize('delete', $program);

        // Safeguard: prevent deletion if dependent student records exist
        if ($program->studentProfiles()->exists()) {
            return response()->json([
                'message' => 'Cannot delete program: active students are enrolled in this program. Please reassign students first.',
                'errors' => ['program' => ['Cannot delete program with enrolled students.']]
            ], 422);
        }

        DB::transaction(function () use ($program) {
            $program->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Program deleted successfully'
        ]);
    }
}