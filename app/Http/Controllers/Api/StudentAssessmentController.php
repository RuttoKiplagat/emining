<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AssessmentScore;
use Illuminate\Http\Request;

class StudentAssessmentController extends Controller
{
    public function index(Request $request)
    {
        $student = $request->user()->studentProfile;
        
        if (!$student) {
            return response()->json(['success' => false, 'message' => 'Not a student'], 403);
        }

        $scores = AssessmentScore::with(['assessment.assessmentType', 'assessment.teacherAssignment.unit'])
            ->where('student_profile_id', $student->id)
            ->whereHas('assessment', function ($q) {
                $q->whereIn('status', ['published', 'locked']); // Do not show drafts
            })
            ->get();

        return response()->json([
            'success' => true,
            'data' => $scores,
        ]);
    }
}