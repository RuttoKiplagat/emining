<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TimetableEntry;
use App\Models\StudentProfile;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentTimetableController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $student = StudentProfile::where('user_id', $user->id)->first();

        if (!$student) {
            abort(403, 'Not a student.');
        }

        // Find all class group IDs this student belongs to
        $classGroupIds = DB::table('class_student')
            ->where('student_profile_id', $student->id)
            ->where('status', 'active')
            ->pluck('class_group_id');

        $entries = TimetableEntry::whereHas('teacherAssignment', function($q) use ($classGroupIds) {
            $q->whereIn('class_group_id', $classGroupIds);
        })
        ->with([
            'room', 
            'teacherAssignment.teacherProfile', 
            'teacherAssignment.unit'
        ])
        ->orderBy('day_of_week')
        ->orderBy('start_time')
        ->get();

        return response()->json(['data' => $entries]);
    }
}

