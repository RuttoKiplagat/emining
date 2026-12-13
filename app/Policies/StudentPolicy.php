<?php

namespace App\Policies;

use App\Models\StudentProfile;
use App\Models\TeacherAssignment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StudentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyPermission(['students.view_all', 'students.view_assigned']);
    }

    public function view(User $user, StudentProfile $student): bool
    {
        if ($user->hasPermission('students.view_all')) {
            return true;
        }
        if ($user->hasPermission('students.view_own') && $user->id === $student->user_id) {
            return true;
        }
        if ($user->hasPermission('students.view_assigned') && $user->teacherProfile) {
            $assignedClassIds = TeacherAssignment::where('teacher_profile_id', $user->teacherProfile->id)
                ->where('status', 'active')
                ->pluck('class_group_id')
                ->filter()
                ->unique()
                ->all();

            if (! empty($assignedClassIds)) {
                return DB::table('class_student')
                    ->whereIn('class_group_id', $assignedClassIds)
                    ->where('student_profile_id', $student->id)
                    ->where('status', 'active')
                    ->exists();
            }
        }

        return false;
    }

    public function create(User $user): bool
    {
        return $user->hasPermission('students.create');
    }

    public function update(User $user, StudentProfile $student): bool
    {
        if ($user->hasPermission('students.update')) {
            return true;
        }
        if ($user->hasPermission('students.update_own_profile') && (int) $user->id === (int) $student->user_id) {
            return true;
        }

        return false;
    }

    public function delete(User $user, StudentProfile $student): bool
    {
        return $user->hasPermission('students.delete');
    }
}
