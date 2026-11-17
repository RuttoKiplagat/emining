<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase9AdmissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'admissions.view', 'slug' => 'admissions.view', 'group' => 'admissions', 'description' => 'View admissions'],
            ['name' => 'admissions.manage', 'slug' => 'admissions.manage', 'group' => 'admissions', 'description' => 'Manage admissions'],
            ['name' => 'admissions.admit', 'slug' => 'admissions.admit', 'group' => 'admissions', 'description' => 'Admit students'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $admissionsRole = Role::where('slug', 'admissions_officer')->first();
        $registrarRole = Role::where('slug', 'registrar')->first();
        $adminRole = Role::where('slug', 'admin')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();

        foreach ([$admissionsRole, $registrarRole, $adminRole, $superAdminRole] as $role) {
            if ($role) {
                $role->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
            }
        }
    }
}
