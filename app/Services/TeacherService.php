<?php
namespace App\Services;

use App\Models\User;
use App\Models\Role;
use App\Models\TeacherProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use App\Enums\TeacherStatus;

class TeacherService
{
    /**
     * Create a new teacher (transactional)
     */
    public function createTeacher(array $data): TeacherProfile
    {
        return DB::transaction(function () use ($data) {
            // 1. Create User Account
            $user = User::create([
                'name' => $data['first_name'] . ' ' . $data['last_name'],
                'email' => $data['email'] ?? null,
                'username' => $data['employee_number'],
                // Generate a temporary secure password
                'password' => Hash::make(Str::random(12)),
                'must_change_password' => true,
                'is_active' => true,
            ]);

            // Assign Teacher Role
            $role = Role::where('slug', 'teacher')->first();
            if ($role) {
                $user->roles()->attach($role->id);
            }

            // 2. Create Teacher Profile
            $profile = TeacherProfile::create([
                'user_id' => $user->id,
                'employee_number' => $data['employee_number'],
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'],
                'other_names' => $data['other_names'] ?? null,
                'date_of_birth' => $data['date_of_birth'] ?? null,
                'gender' => $data['gender'] ?? null,
                'national_id' => $data['national_id'] ?? null,
                'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null,
                'qualifications' => $data['qualifications'] ?? null,
                'hire_date' => $data['hire_date'] ?? null,
                'status' => TeacherStatus::ACTIVE,
            ]);

            // 3. Attach Departments
            if (!empty($data['department_ids']) && is_array($data['department_ids'])) {
                $profile->departments()->sync($data['department_ids']);
            }

            return $profile->load('user', 'departments');
        });
    }

    /**
     * Update existing teacher
     */
    public function updateTeacher(TeacherProfile $teacher, array $data, User $updatedBy = null): TeacherProfile
    {
        return DB::transaction(function () use ($teacher, $data, $updatedBy) {
            // Defense in Depth: Positive allowlist for self-service teacher profile updates
            if ($updatedBy && ! $updatedBy->hasPermission('teachers.manage')) {
                $data = \Illuminate\Support\Arr::only($data, [
                    'first_name',
                    'last_name',
                    'other_names',
                    'phone',
                    'alternative_phone',
                    'address',
                    'specialization',
                    'qualification',
                ]);
            }

            $teacher->update($data);

            // Sync departments if provided
            if (isset($data['department_ids']) && is_array($data['department_ids'])) {
                $teacher->departments()->sync($data['department_ids']);
            }

            $newStatus = $teacher->status instanceof TeacherStatus
                ? $teacher->status->value
                : (string) $teacher->status;

            if ($newStatus === TeacherStatus::TERMINATED->value && $teacher->user_id) {
                $linkedUser = User::whereKey($teacher->user_id)->lockForUpdate()->first();
                if ($linkedUser) {
                    $linkedUser->update(['is_active' => false]);
                    $linkedUser->tokens()->delete();
                }
            }

            return $teacher->fresh('departments');
        });
    }
}
