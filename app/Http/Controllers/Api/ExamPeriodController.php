<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamPeriod;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ExamPeriodController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', ExamPeriod::class);

        return response()->json([
            'success' => true,
            'data' => ExamPeriod::with(['academicYear', 'semester'])->get(),
        ]);
    }

    public function store(Request $request)
    {
        Gate::authorize('create', ExamPeriod::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'academic_year_id' => 'required|exists:academic_years,id',
            'semester_id' => 'required|exists:semesters,id',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $period = ExamPeriod::create($validated);

        return response()->json([
            'success' => true,
            'data' => $period,
            'message' => 'Exam period created successfully',
        ], 201);
    }
}