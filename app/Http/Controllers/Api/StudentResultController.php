<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StudentUnitResult;
use App\Models\StudentSemesterSummary;
use Illuminate\Http\Request;

class StudentResultController extends Controller
{
    public function index(Request $request)
    {
        if (!$request->user()->hasRole('student')) {
            abort(403, 'Only students can view their own results via this endpoint.');
        }

        $profile = $request->user()->studentProfile;
        if (!$profile) abort(404, 'Student profile not found');

        $summaries = StudentSemesterSummary::where('student_profile_id', $profile->id)->get();
        $results = StudentUnitResult::with('unit')
            ->where('student_profile_id', $profile->id)
            ->where('is_published', true)
            ->get();

        return response()->json([
            'summaries' => $summaries,
            'results' => $results
        ]);
    }
}