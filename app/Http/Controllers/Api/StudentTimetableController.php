<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Enums\EnrollmentStatus;
use App\Enums\StudentStatus;
use App\Enums\TeacherAssignmentStatus;
use App\Http\Controllers\Controller;
use App\Models\StudentEnrollment;
use App\Models\StudentProfile;
use App\Models\TimetableEntry;
use App\Models\UnitRegistration;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StudentTimetableController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->hasRole('student') || ! $user->hasPermission('timetable.view')) {
            abort(403, 'Not authorized to access student timetable.');
        }

        $student = StudentProfile::where('user_id', $user->id)->first();

        if (! $student) {
            return response()->json(['has_profile' => false, 'data' => [], 'filters' => ['semesters' => []]]);
        }

        $studentStatus = $student->status instanceof StudentStatus
            ? $student->status
            : StudentStatus::tryFrom((string) $student->status);

        if ($studentStatus && $studentStatus !== StudentStatus::ACTIVE) {
            return response()->json(['has_profile' => true, 'data' => [], 'filters' => ['semesters' => []]]);
        }

        $enrollments = StudentEnrollment::where('student_profile_id', $student->id)->get();
        $closedAcademicYearIds = $enrollments
            ->groupBy('academic_year_id')
            ->filter(fn ($group) => $group->every(function (StudentEnrollment $e) {
                $st = $e->status instanceof EnrollmentStatus ? $e->status : EnrollmentStatus::tryFrom((string) $e->status);

                return ! in_array($st, [EnrollmentStatus::ACTIVE, EnrollmentStatus::PENDING], true);
            }))
            ->keys()
            ->map(fn ($id) => (int) $id)
            ->all();

        // Find active class group IDs excluding closed/completed enrollment periods
        $classGroupIds = DB::table('class_student')
            ->join('classes', 'classes.id', '=', 'class_student.class_group_id')
            ->where('class_student.student_profile_id', $student->id)
            ->where('class_student.status', 'active')
            ->whereNull('classes.deleted_at')
            ->when(! empty($closedAcademicYearIds), fn ($q) => $q->whereNotIn('classes.academic_year_id', $closedAcademicYearIds))
            ->pluck('class_student.class_group_id');

        // Exclude units explicitly dropped by the student for a given semester
        $regs = UnitRegistration::with(['items:id,unit_registration_id,unit_id,status'])
            ->where('student_profile_id', $student->id)
            ->get();
        $activeRegPairs = [];
        $droppedRegPairs = [];
        foreach ($regs as $reg) {
            foreach ($reg->items as $it) {
                $k = ((int) $reg->semester_id).':'.((int) $it->unit_id);
                if (strtolower((string) $it->status) === 'dropped') {
                    $droppedRegPairs[$k] = true;
                } elseif ($reg->status !== 'rejected') {
                    $activeRegPairs[$k] = true;
                }
            }
        }

        $allPublished = TimetableEntry::published()
            ->whereHas('teacherAssignment', function ($q) use ($classGroupIds) {
                $q->whereIn('class_group_id', $classGroupIds)
                    ->where('status', TeacherAssignmentStatus::ACTIVE->value);
            })
            ->with([
                'room:id,name,code,type,capacity,building,floor',
                'teacherAssignment:id,teacher_profile_id,unit_id,class_group_id,academic_year_id,semester_id,status',
                'teacherAssignment.teacherProfile:id,employee_number,first_name,last_name',
                'teacherAssignment.unit:id,code,name',
                'teacherAssignment.classGroup:id,code,name',
                'teacherAssignment.semester:id,academic_year_id,code,name',
                'teacherAssignment.academicYear:id,code,name',
            ])
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get()
            ->filter(function (TimetableEntry $entry) use ($activeRegPairs, $droppedRegPairs) {
                $ta = $entry->teacherAssignment;
                if (! $ta) {
                    return false;
                }
                $k = ((int) $ta->semester_id).':'.((int) $ta->unit_id);

                return ! (isset($droppedRegPairs[$k]) && ! isset($activeRegPairs[$k]));
            })
            ->values();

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
