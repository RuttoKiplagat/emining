<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase8FinanceSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['name' => 'finance.view_all', 'slug' => 'finance.view_all', 'group' => 'finance', 'description' => 'View all finance records'],
            ['name' => 'finance.view_own', 'slug' => 'finance.view_own', 'group' => 'finance', 'description' => 'View own finance records'],
            ['name' => 'finance.manage_structures', 'slug' => 'finance.manage_structures', 'group' => 'finance', 'description' => 'Manage fee structures'],
            ['name' => 'finance.record_payment', 'slug' => 'finance.record_payment', 'group' => 'finance', 'description' => 'Record payments'],
            ['name' => 'finance.issue_receipt', 'slug' => 'finance.issue_receipt', 'group' => 'finance', 'description' => 'Issue receipts'],
            ['name' => 'finance.edit_transaction', 'slug' => 'finance.edit_transaction', 'group' => 'finance', 'description' => 'Edit transactions'],
            ['name' => 'finance.view_reports', 'slug' => 'finance.view_reports', 'group' => 'finance', 'description' => 'View finance reports'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $financeRole = Role::where('slug', 'finance_officer')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();
        $studentRole = Role::where('slug', 'student')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();

        if ($financeRole) {
            $financeRole->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
        }

        if ($superAdminRole) {
            $superAdminRole->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
        }
        
        if ($studentRole) {
            $studentRole->permissions()->syncWithoutDetaching([
                Permission::where('slug', 'finance.view_own')->first()->id
            ]);
        }
    }
}
