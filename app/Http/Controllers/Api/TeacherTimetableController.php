<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\TeacherAssignmentStatus;
use App\Enums\TeacherStatus;
use App\Http\Controllers\Controller;
use App\Models\TeacherProfile;
use App\Models\TimetableEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeacherTimetableController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('teacher') || ! $user->hasPermission('timetable.view')) {
            abort(403, 'Not authorized to access teacher timetable.');
        }

        $teacher = TeacherProfile::where('user_id', $user->id)->first();
        if (! $teacher) {
            return response()->json(['has_profile' => false, 'data' => [], 'filters' => ['semesters' => []]]);
        }

        $tStatus = $teacher->status instanceof TeacherStatus
            ? $teacher->status->value
            : strtolower((string) ($teacher->status ?? 'active'));

        if ($tStatus !== '' && $tStatus !== TeacherStatus::ACTIVE->value) {
            return response()->json(['has_profile' => true, 'data' => [], 'filters' => ['semesters' => []]]);
        }

        $allPublished = TimetableEntry::published()
            ->whereHas('teacherAssignment', function ($q) use ($teacher) {
                $q->where('teacher_profile_id', $teacher->id)
                    ->where('status', TeacherAssignmentStatus::ACTIVE->value);
            })
            ->with([
                'room:id,name,code,type,capacity,building,floor',
                'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
                'teacherAssignment.classGroup:id,code,name,capacity',
                'teacherAssignment.unit:id,code,name',
                'teacherAssignment.semester:id,academic_year_id,code,name',
                'teacherAssignment.academicYear:id,code,name',
            ])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        $availableSemesters = $allPublished
            ->map(fn (TimetableEntry $e) => $e->teacherAssignment?->semester ? [
                'id' => $e->teacherAssignment->semester->id,
                'name' => $e->teacherAssignment->semester->name,
                'academic_year_name' => $e->teacherAssignment->academicYear?->name,
            ] : null)
            ->filter()
            ->unique('id')
            ->values()
            ->all();

        $filtered = $allPublished;
        if ($request->filled('semester_id')) {
            $semId = (int) $request->input('semester_id');
            $filtered = $filtered->filter(fn (TimetableEntry $e) => (int) $e->teacherAssignment?->semester_id === $semId)->values();
        }
        if ($request->filled('academic_year_id')) {
            $ayId = (int) $request->input('academic_year_id');
            $filtered = $filtered->filter(fn (TimetableEntry $e) => (int) $e->teacherAssignment?->academic_year_id === $ayId)->values();
        }

        return response()->json([
            'has_profile' => true,
            'data' => $filtered,
            'filters' => [
                'semesters' => $availableSemesters,
            ],
        ]);
    }
}
