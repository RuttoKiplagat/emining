<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase10TimetableSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'Manage Rooms', 'slug' => 'rooms.manage', 'group' => 'timetable', 'description' => 'Create and edit rooms'],
            ['name' => 'View Timetable', 'slug' => 'timetable.view', 'group' => 'timetable', 'description' => 'View full timetable'],
            ['name' => 'Manage Timetable', 'slug' => 'timetable.manage', 'group' => 'timetable', 'description' => 'Create and edit timetable entries'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $registrarRole = Role::where('slug', 'registrar')->first();
        $adminRole = Role::where('slug', 'admin')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();

        foreach ([$registrarRole, $adminRole, $superAdminRole] as $role) {
            if ($role) {
                $role->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
            }
        }
    }
}
