<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ResultConsolidationService;
use App\Models\StudentProfile;
use App\Models\Unit;
use App\Models\Semester;
use App\Models\GradingScheme;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\DB;

class ResultProcessingController extends Controller
{
    protected $service;

    public function __construct(ResultConsolidationService $service)
    {
        $this->service = $service;
    }

    public function processSemesterUnit(Request $request)
    {
        // Require explicit permission, e.g. results.process
        if (!$request->user()->hasPermission('results.process')) {
            abort(403);
        }

        $validated = $request->validate([
            'semester_id' => 'required|exists:semesters,id',
            'unit_id' => 'required|exists:units,id',
            'student_id' => 'required|exists:student_profiles,id',
            'grading_scheme_id' => 'nullable|exists:grading_schemes,id',
        ]);

        $scheme = isset($validated['grading_scheme_id']) 
            ? GradingScheme::findOrFail($validated['grading_scheme_id'])
            : GradingScheme::where('is_default', true)->firstOrFail();

        $result = $this->service->processUnitResult(
            $validated['student_id'],
            $validated['unit_id'],
            $validated['semester_id'],
            $scheme
        );

        $summary = $this->service->calculateSemesterSummary(
            $validated['student_id'],
            $validated['semester_id']
        );

        return response()->json([
            'message' => 'Result processed successfully',
            'data' => [
                'unit_result' => $result,
                'summary' => $summary
            ]
        ]);
    }
}