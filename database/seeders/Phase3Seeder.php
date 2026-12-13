<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class Phase3Seeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'View all students', 'slug' => 'students.view_all', 'group' => 'students', 'description' => 'Can view any student profile'],
            ['name' => 'View own student profile', 'slug' => 'students.view_own', 'group' => 'students', 'description' => 'Can view their own student profile'],
            ['name' => 'View assigned students', 'slug' => 'students.view_assigned', 'group' => 'students', 'description' => 'Teachers can view students in their classes'],
            ['name' => 'Create students', 'slug' => 'students.create', 'group' => 'students', 'description' => 'Can provision new students'],
            ['name' => 'Update students', 'slug' => 'students.update', 'group' => 'students', 'description' => 'Can modify any student profile'],
            ['name' => 'Update own student profile', 'slug' => 'students.update_own_profile', 'group' => 'students', 'description' => 'Can update allowed fields on their own profile'],
            ['name' => 'Delete students', 'slug' => 'students.delete', 'group' => 'students', 'description' => 'Can delete/archive students'],
            
            ['name' => 'View all teachers', 'slug' => 'teachers.view_all', 'group' => 'teachers', 'description' => 'Can view any teacher profile'],
            ['name' => 'View own teacher profile', 'slug' => 'teachers.view_own', 'group' => 'teachers', 'description' => 'Can view their own teacher profile'],
            ['name' => 'Manage teachers', 'slug' => 'teachers.manage', 'group' => 'teachers', 'description' => 'Can create, update, delete teachers'],
            ['name' => 'Update own teacher profile', 'slug' => 'teachers.update_own_profile', 'group' => 'teachers', 'description' => 'Can update allowed fields on their own profile'],
        ];

        foreach ($permissions as $perm) {
            Permission::updateOrCreate(['slug' => $perm['slug']], $perm);
        }

        // Attach to Super Admin
        $superAdmin = Role::where('slug', 'super_admin')->first();
        if ($superAdmin) {
            $allPerms = Permission::whereIn('group', ['students', 'teachers'])->pluck('id');
            $superAdmin->permissions()->syncWithoutDetaching($allPerms);
        }

        // Attach to Student
        $studentRole = Role::where('slug', 'student')->first();
        if ($studentRole) {
            $studentPerms = Permission::whereIn('slug', ['students.view_own', 'students.update_own_profile'])->pluck('id');
            $studentRole->permissions()->syncWithoutDetaching($studentPerms);
        }

        // Attach to Teacher (strictly assigned students only — never students.view_all)
        $teacherRole = Role::where('slug', 'teacher')->first();
        if ($teacherRole) {
            $teacherPerms = Permission::whereIn('slug', ['students.view_assigned', 'teachers.view_own', 'teachers.update_own_profile'])->pluck('id');
            $teacherRole->permissions()->syncWithoutDetaching($teacherPerms);
        }
        
        // Ensure student and teacher user accounts exist for testing
        if (!User::where('username', 'TEST_STUDENT')->exists()) {
            $studentUser = User::create([
                'name' => 'Test Student',
                'email' => 'student@emining.local',
                'username' => 'TEST_STUDENT',
                'password' => Hash::make('password123'),
                'is_active' => true,
            ]);
            $studentUser->roles()->attach($studentRole->id);
            
            \App\Models\StudentProfile::create([
                'user_id' => $studentUser->id,
                'admission_number' => 'TEST_STUDENT',
                'first_name' => 'Test',
                'last_name' => 'Student',
                'program_id' => 1,
                'intake_id' => 1,
                'status' => \App\Enums\StudentStatus::ACTIVE,
            ]);
        }
    }
}
