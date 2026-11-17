<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase11DocumentsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'View All Documents', 'slug' => 'documents.view_all', 'group' => 'documents', 'description' => 'View all user documents'],
            ['name' => 'Manage Documents', 'slug' => 'documents.manage', 'group' => 'documents', 'description' => 'Manage user documents'],
            ['name' => 'Verify Documents', 'slug' => 'documents.verify', 'group' => 'documents', 'description' => 'Verify documents'],
            ['name' => 'Delete Documents', 'slug' => 'documents.delete', 'group' => 'documents', 'description' => 'Delete documents'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $adminRole = Role::where('slug', 'admin')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();
        $registrarRole = Role::where('slug', 'registrar')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();

        foreach ([$adminRole, $superAdminRole, $registrarRole] as $role) {
            if ($role) {
                $role->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
            }
        }
    }
}
