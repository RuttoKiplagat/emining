<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TimetableEntry;
use App\Models\TeacherProfile;
use Illuminate\Http\Request;

class TeacherTimetableController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $teacher = TeacherProfile::where('user_id', $user->id)->first();

        if (!$teacher) {
            abort(403, 'Not a teacher.');
        }

        $entries = TimetableEntry::whereHas('teacherAssignment', function($q) use ($teacher) {
            $q->where('teacher_profile_id', $teacher->id);
        })
        ->with([
            'room', 
            'teacherAssignment.classGroup', 
            'teacherAssignment.unit'
        ])
        ->orderBy('day_of_week')
        ->orderBy('start_time')
        ->get();

        return response()->json(['data' => $entries]);
    }
}
