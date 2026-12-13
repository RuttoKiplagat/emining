<?php
namespace App\Policies;
use App\Models\User;
use App\Models\TeacherProfile;
class TeacherPolicy {
    public function viewAny(User $user): bool { return $user->hasPermission("teachers.view_all"); }
    public function view(User $user, TeacherProfile $teacher): bool {
        if ($user->hasPermission("teachers.view_all")) return true;
        if ($user->hasPermission("teachers.view_own") && (int) $user->id === (int) $teacher->user_id) return true;
        return false;
    }
    public function create(User $user): bool { return $user->hasPermission("teachers.manage"); }
    public function update(User $user, TeacherProfile $teacher): bool {
        if ($user->hasPermission("teachers.manage")) return true;
        if ($user->hasPermission("teachers.update_own_profile") && (int) $user->id === (int) $teacher->user_id) return true;
        return false;
    }
    public function delete(User $user, TeacherProfile $teacher): bool { return $user->hasPermission("teachers.manage"); }
}
