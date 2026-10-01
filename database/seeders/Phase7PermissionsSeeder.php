<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase7PermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'grading_schemes.view', 'slug' => 'grading_schemes.view', 'group' => 'grading', 'description' => 'View grading schemes'],
            ['name' => 'grading_schemes.manage', 'slug' => 'grading_schemes.manage', 'group' => 'grading', 'description' => 'Create and edit grading schemes'],
            ['name' => 'results.process', 'slug' => 'results.process', 'group' => 'grading', 'description' => 'Process results'],
            ['name' => 'results.approve', 'slug' => 'results.approve', 'group' => 'grading', 'description' => 'Approve results'],
            ['name' => 'results.publish', 'slug' => 'results.publish', 'group' => 'grading', 'description' => 'Publish results'],
            ['name' => 'results.freeze', 'slug' => 'results.freeze', 'group' => 'grading', 'description' => 'Freeze transcripts'],
            ['name' => 'results.view_all', 'slug' => 'results.view_all', 'group' => 'grading', 'description' => 'View all results'],
            ['name' => 'results.override_lock', 'slug' => 'results.override_lock', 'group' => 'grading', 'description' => 'Override locked results'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $adminRole = Role::where('slug', 'admin')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();

        if ($adminRole) {
            $adminRole->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
        }

        if ($superAdminRole) {
            $superAdminRole->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
        }
    }
}

