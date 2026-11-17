<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase12ReportsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'View Academic Reports', 'slug' => 'reports.view_academic', 'group' => 'reports', 'description' => 'View unit performance, transcripts, attendance deficits'],
            ['name' => 'View Finance Reports', 'slug' => 'reports.view_finance', 'group' => 'reports', 'description' => 'View fee collection and defaulters'],
            ['name' => 'View Admissions Reports', 'slug' => 'reports.view_admissions', 'group' => 'reports', 'description' => 'View enrollment stats and admission funnels'],
            ['name' => 'Export Reports', 'slug' => 'reports.export', 'group' => 'reports', 'description' => 'Export institutional reports'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $superAdminRole = Role::where('slug', 'super_admin')->first();
        $adminRole = Role::where('slug', 'admin')->first();
        $registrarRole = Role::where('slug', 'registrar')->first();
        $financeRole = Role::where('slug', 'finance_officer')->first();
        $admissionsRole = Role::where('slug', 'admissions_officer')->first();

        $academicPerms = Permission::whereIn('slug', ['reports.view_academic', 'reports.export'])->pluck('id')->toArray();
        $financePerms = Permission::whereIn('slug', ['reports.view_finance', 'reports.export'])->pluck('id')->toArray();
        $admissionsPerms = Permission::whereIn('slug', ['reports.view_admissions', 'reports.export'])->pluck('id')->toArray();
        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->pluck('id')->toArray();

        if ($superAdminRole) $superAdminRole->permissions()->syncWithoutDetaching($allPerms);
        if ($adminRole) $adminRole->permissions()->syncWithoutDetaching($allPerms);
        if ($registrarRole) $registrarRole->permissions()->syncWithoutDetaching(array_merge($academicPerms, $admissionsPerms));
        if ($financeRole) $financeRole->permissions()->syncWithoutDetaching($financePerms);
        if ($admissionsRole) $admissionsRole->permissions()->syncWithoutDetaching($admissionsPerms);
    }
}
