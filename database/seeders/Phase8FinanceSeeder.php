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
            ['name' => 'View All Finance', 'slug' => 'finance.view_all', 'group' => 'finance', 'description' => 'View all finance records'],
            ['name' => 'View Own Finance', 'slug' => 'finance.view_own', 'group' => 'finance', 'description' => 'View own finance records'],
            ['name' => 'Manage Fee Structures', 'slug' => 'finance.manage_structures', 'group' => 'finance', 'description' => 'Manage fee structures'],
            ['name' => 'Manage Student Financial Accounts', 'slug' => 'finance.manage_accounts', 'group' => 'finance', 'description' => 'Provision and manage student financial accounts'],
            ['name' => 'Manage Invoices', 'slug' => 'finance.manage_invoices', 'group' => 'finance', 'description' => 'Create and manage student invoices'],
            ['name' => 'Record Payment', 'slug' => 'finance.record_payment', 'group' => 'finance', 'description' => 'Record payments'],
            ['name' => 'Issue Receipt', 'slug' => 'finance.issue_receipt', 'group' => 'finance', 'description' => 'Issue receipts'],
            ['name' => 'Edit Transaction', 'slug' => 'finance.edit_transaction', 'group' => 'finance', 'description' => 'Edit transactions'],
            ['name' => 'Process Refund', 'slug' => 'finance.process_refund', 'group' => 'finance', 'description' => 'Process fee refunds'],
            ['name' => 'Perform Financial Adjustments', 'slug' => 'finance.perform_adjustments', 'group' => 'finance', 'description' => 'Perform financial adjustments'],
            ['name' => 'View Financial Reports', 'slug' => 'finance.view_reports', 'group' => 'finance', 'description' => 'View finance reports'],
            ['name' => 'Reconcile External Transactions', 'slug' => 'finance.reconcile', 'group' => 'finance', 'description' => 'Reconcile external provider transactions'],
            ['name' => 'Import Bank Statements', 'slug' => 'finance.import_statements', 'group' => 'finance', 'description' => 'Import CSV bank statements'],
            ['name' => 'Verify Provider Payments', 'slug' => 'finance.verify_payments', 'group' => 'finance', 'description' => 'Verify external provider transactions'],
        ];

        foreach ($permissions as $perm) {
            Permission::firstOrCreate(['slug' => $perm['slug']], $perm);
        }

        $financeRole = Role::where('slug', 'finance_officer')->first();
        $superAdminRole = Role::where('slug', 'super_admin')->first();
        $studentRole = Role::where('slug', 'student')->first();

        $allPerms = Permission::whereIn('slug', array_column($permissions, 'slug'))->get();
        $officerPerms = $allPerms->where('slug', '!=', 'finance.view_own');

        if ($financeRole) {
            $financeRole->permissions()->syncWithoutDetaching($officerPerms->pluck('id')->toArray());
            $exportPerm = Permission::where('slug', 'reports.export')->first();
            if ($exportPerm) {
                $financeRole->permissions()->syncWithoutDetaching([$exportPerm->id]);
            }
        }

        if ($superAdminRole) {
            $superAdminRole->permissions()->syncWithoutDetaching($allPerms->pluck('id')->toArray());
        }

        if ($studentRole) {
            $ownPerm = Permission::where('slug', 'finance.view_own')->first();
            if ($ownPerm) {
                $studentRole->permissions()->syncWithoutDetaching([$ownPerm->id]);
            }
        }
    }
}
