<?php
namespace App\Policies;
use App\Models\User;
use App\Models\StudentProfile;
class StudentPolicy {
    public function viewAny(User $user): bool { return $user->hasAnyPermission(["students.view_all", "students.view_assigned"]); }
    public function view(User $user, StudentProfile $student): bool {
        if ($user->hasPermission("students.view_all")) return true;
        if ($user->hasPermission("students.view_own") && $user->id === $student->user_id) return true;
        return false;
    }
    public function create(User $user): bool { return $user->hasPermission("students.create"); }
    public function update(User $user, StudentProfile $student): bool {
        if ($user->hasPermission("students.update")) return true;
        if ($user->hasPermission("students.update_own_profile") && $user->id == $student->user_id) return true;
        return false;
    }
    public function delete(User $user, StudentProfile $student): bool { return $user->hasPermission("students.delete"); }
}
