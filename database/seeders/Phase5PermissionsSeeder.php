<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase5PermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['slug' => 'attendance.view_all', 'name' => 'View All Attendance', 'group' => 'attendance'],
            ['slug' => 'attendance.take', 'name' => 'Take Attendance', 'group' => 'attendance'],
            ['slug' => 'attendance.override_lock', 'name' => 'Override Attendance Lock', 'group' => 'attendance'],
        ];

        foreach ($permissions as $p) {
            Permission::firstOrCreate(['slug' => $p['slug']], $p);
        }

        $superAdmin = Role::where('slug', 'super_admin')->first();
        if ($superAdmin) {
            $superAdmin->permissions()->syncWithoutDetaching(Permission::pluck('id'));
        }

        $admin = Role::where('slug', 'admin')->first();
        if ($admin) {
            $admin->permissions()->syncWithoutDetaching(Permission::where('group', 'attendance')->pluck('id'));
        }

        $teacher = Role::where('slug', 'teacher')->first();
        if ($teacher) {
            $teacher->permissions()->syncWithoutDetaching(Permission::whereIn('slug', ['attendance.take'])->pluck('id'));
        }
    }
}
