<?php

namespace App\Policies;

use App\Models\TeacherAssignment;
use App\Models\User;

class TeacherAssignmentPolicy
{
    public function viewAny(User $user) { return $user->hasPermission('teacher_assignments.view'); }
    public function view(User $user, TeacherAssignment $teacherAssignment) { return $user->hasPermission('teacher_assignments.view'); }
    public function create(User $user) { return $user->hasPermission('teacher_assignments.manage'); }
    public function update(User $user, TeacherAssignment $teacherAssignment) { return $user->hasPermission('teacher_assignments.manage'); }
    public function delete(User $user, TeacherAssignment $teacherAssignment) { return $user->hasPermission('teacher_assignments.manage'); }
}