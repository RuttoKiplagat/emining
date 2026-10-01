<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GradingScheme;
use App\Models\GradingSchemeRule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class GradingSchemeController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', GradingScheme::class);
        return response()->json([
            'data' => GradingScheme::with('rules')->get()
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', GradingScheme::class);
        
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:grading_schemes',
            'description' => 'nullable|string',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
            'rules' => 'required|array|min:1',
            'rules.*.min_score' => 'required|numeric|min:0',
            'rules.*.max_score' => 'required|numeric|gte:rules.*.min_score',
            'rules.*.grade' => 'required|string|max:5',
            'rules.*.grade_point' => 'required|numeric|min:0',
            'rules.*.classification' => 'nullable|string',
            'rules.*.is_passing' => 'boolean',
        ]);

        if ($validated['is_default'] ?? false) {
            GradingScheme::where('is_default', true)->update(['is_default' => false]);
        }

        // Validate overlaps
        usort($validated['rules'], fn($a, $b) => $a['min_score'] <=> $b['min_score']);
        for ($i = 0; $i < count($validated['rules']) - 1; $i++) {
            if ($validated['rules'][$i]['max_score'] >= $validated['rules'][$i + 1]['min_score']) {
                return response()->json(['message' => 'Grading rules cannot overlap'], 422);
            }
        }

        $scheme = GradingScheme::create($validated);

        foreach ($validated['rules'] as $ruleData) {
            $scheme->rules()->create($ruleData);
        }

        return response()->json(['data' => $scheme->load('rules')], 201);
    }
}
