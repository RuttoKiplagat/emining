<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AdmissionsService;
use App\Models\AdmissionApplication;
use Illuminate\Http\Request;

class AdmissionApplicationController extends Controller
{
    protected $service;

    public function __construct(AdmissionsService $service)
    {
        $this->service = $service;
    }

    public function index(Request $request)
    {
        if (!$request->user()->hasPermission('admissions.view')) {
            abort(403);
        }
        return response()->json(['data' => AdmissionApplication::with(['program', 'intake', 'student', 'reviewer'])->get()]);
    }

    // Public endpoint
    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:100',
            'last_name' => 'required|string|max:100',
            'middle_name' => 'nullable|string|max:100',
            'email' => 'nullable|email|max:150',
            'phone' => 'required|string|max:50',
            'dob' => 'required|date',
            'gender' => 'required|in:Male,Female,Other',
            'national_id' => 'nullable|string|max:50',
            'address' => 'nullable|string',
            'program_id' => 'required|exists:programs,id',
            'intake_id' => 'required|exists:intakes,id',
        ]);

        $application = $this->service->submitApplication($validated);
        return response()->json(['data' => $application], 201);
    }

    public function review(Request $request, int $id)
    {
        if (!$request->user()->hasPermission('admissions.admit')) {
            abort(403);
        }

        $validated = $request->validate([
            'status' => 'required|in:under_review,approved,rejected',
            'remarks' => 'nullable|string'
        ]);

        $application = $this->service->reviewApplication(
            $id,
            $validated['status'],
            $request->user()->id,
            $validated['remarks'] ?? null
        );

        return response()->json(['data' => $application]);
    }
}
