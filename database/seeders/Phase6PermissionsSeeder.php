<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class Phase6PermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            ['slug' => 'assessments.view_all', 'name' => 'View All Assessments', 'group' => 'assessments'],
            ['slug' => 'assessments.create', 'name' => 'Create Assessments', 'group' => 'assessments'],
            ['slug' => 'assessments.update', 'name' => 'Update Assessments', 'group' => 'assessments'],
            ['slug' => 'assessments.score_all', 'name' => 'Score All Assessments', 'group' => 'assessments'],
            ['slug' => 'assessment.override_lock', 'name' => 'Override Assessment Lock', 'group' => 'assessments'],
            
            ['slug' => 'exams.view', 'name' => 'View Exams', 'group' => 'exams'],
            ['slug' => 'exams.manage_periods', 'name' => 'Manage Exam Periods', 'group' => 'exams'],
            ['slug' => 'exams.manage_papers', 'name' => 'Manage Exam Papers', 'group' => 'exams'],
            ['slug' => 'exams.enter_marks', 'name' => 'Enter Exam Marks', 'group' => 'exams'],
            ['slug' => 'examination.override_lock', 'name' => 'Override Exam Lock', 'group' => 'exams'],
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
            $admin->permissions()->syncWithoutDetaching(Permission::whereIn('group', ['assessments', 'exams'])->pluck('id'));
        }
    }
}
