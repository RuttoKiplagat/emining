<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssessmentType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AssessmentTypeController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', AssessmentType::class);

        return response()->json([
            'success' => true,
            'data' => AssessmentType::all(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', AssessmentType::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:255|unique:assessment_types,code',
            'default_weight' => 'required|numeric|min:0',
            'is_active' => 'boolean',
        ]);

        $type = AssessmentType::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Assessment type created successfully',
            'data' => $type,
        ], 201);
    }
}
