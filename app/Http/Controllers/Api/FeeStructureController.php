<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FeeStructure;
use Illuminate\Http\Request;

class FeeStructureController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasPermission('finance.view_all')) {
            abort(403);
        }
        return response()->json(['data' => FeeStructure::all()]);
    }

    public function store(Request $request)
    {
        if (!$request->user()->hasPermission('finance.manage_structures')) {
            abort(403);
        }
        
        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'program_id' => 'nullable|exists:programs,id',
            'academic_year_id' => 'nullable|exists:academic_years,id',
            'amount' => 'required|numeric|min:0',
            'type' => 'required|in:tuition,exam,library,activity,other',
            'is_active' => 'boolean',
        ]);

        $fee = FeeStructure::create($validated);
        return response()->json(['data' => $fee], 201);
    }
}