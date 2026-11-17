<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    protected $service;

    public function __construct(ReportService $service)
    {
        $this->service = $service;
    }

    public function performance(Request $request, int $unitId)
    {
        if (!$request->user()->hasPermission('reports.view_academic')) {
            abort(403);
        }
        
        $filters = $request->only(['academic_year_id', 'semester_id']);
        return response()->json(['data' => $this->service->getUnitPerformance($unitId, $filters)]);
    }

    public function transcript(Request $request, int $studentId)
    {
        // A student can view their own transcript, others need academic reporting permissions
        $user = $request->user();
        if ($user->hasRole('student')) {
            $studentProfile = \App\Models\StudentProfile::where('user_id', $user->id)->first();
            if (!$studentProfile || $studentProfile->id !== $studentId) {
                abort(403, 'Unauthorized access to transcript.');
            }
        } elseif (!$user->hasPermission('reports.view_academic')) {
            abort(403);
        }

        return response()->json(['data' => $this->service->getStudentTranscript($studentId)]);
    }

    public function attendanceDeficit(Request $request)
    {
        if (!$request->user()->hasPermission('reports.view_academic')) {
            abort(403);
        }

        $threshold = (float)$request->input('threshold', 75.0);
        $filters = $request->only(['academic_year_id', 'semester_id']);
        return response()->json($this->service->getAttendanceDeficits($threshold, $filters));
    }

    public function feeCollection(Request $request)
    {
        if (!$request->user()->hasPermission('reports.view_finance')) {
            abort(403);
        }

        $filters = $request->only(['academic_year_id', 'semester_id', 'from', 'to']);
        return response()->json(['data' => $this->service->getFeeCollection($filters)]);
    }

    public function feeDefaulters(Request $request)
    {
        if (!$request->user()->hasPermission('reports.view_finance')) {
            abort(403);
        }

        $filters = $request->only(['program_id']);
        return response()->json($this->service->getFeeDefaulters($filters));
    }

    public function enrollmentStats(Request $request)
    {
        if (!$request->user()->hasPermission('reports.view_admissions')) {
            abort(403);
        }

        $filters = $request->only(['academic_year_id', 'program_id', 'intake_id']);
        return response()->json(['data' => $this->service->getEnrollmentStats($filters)]);
    }

    public function admissionsFunnel(Request $request)
    {
        if (!$request->user()->hasPermission('reports.view_admissions')) {
            abort(403);
        }

        $filters = $request->only(['intake_id']);
        return response()->json(['data' => $this->service->getAdmissionsFunnel($filters)]);
    }
}
