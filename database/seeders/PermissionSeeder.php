<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use App\Models\Permission;
use App\Models\Role;

class PermissionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $permissions = [
            // Users
            ['name' => 'View Users', 'slug' => 'users.view', 'group' => 'users'],
            ['name' => 'Create Users', 'slug' => 'users.create', 'group' => 'users'],
            ['name' => 'Update Users', 'slug' => 'users.update', 'group' => 'users'],
            ['name' => 'Delete Users', 'slug' => 'users.delete', 'group' => 'users'],
            ['name' => 'Manage User Roles', 'slug' => 'users.manage_roles', 'group' => 'users'],

            // Students
            ['name' => 'View All Students', 'slug' => 'students.view_all', 'group' => 'students'],
            ['name' => 'View Own Student Profile', 'slug' => 'students.view_own', 'group' => 'students'],
            ['name' => 'View Assigned Students', 'slug' => 'students.view_assigned', 'group' => 'students'],
            ['name' => 'Create Students', 'slug' => 'students.create', 'group' => 'students'],
            ['name' => 'Update Students', 'slug' => 'students.update', 'group' => 'students'],
            ['name' => 'Update Own Profile', 'slug' => 'students.update_own_profile', 'group' => 'students'],

            // Departments
            ['name' => 'View Departments', 'slug' => 'departments.view', 'group' => 'departments'],
            ['name' => 'Manage Departments', 'slug' => 'departments.manage', 'group' => 'departments'],

            // Programs
            ['name' => 'View Programs', 'slug' => 'programs.view', 'group' => 'programs'],
            ['name' => 'Manage Programs', 'slug' => 'programs.manage', 'group' => 'programs'],

            // Units
            ['name' => 'View Units', 'slug' => 'units.view', 'group' => 'units'],
            ['name' => 'Manage Units', 'slug' => 'units.manage', 'group' => 'units'],

            // Academic Calendar
            ['name' => 'View Academic Years', 'slug' => 'academic_years.view', 'group' => 'academic'],
            ['name' => 'Manage Academic Years', 'slug' => 'academic_years.manage', 'group' => 'academic'],
            ['name' => 'View Semesters', 'slug' => 'semesters.view', 'group' => 'academic'],
            ['name' => 'Manage Semesters', 'slug' => 'semesters.manage', 'group' => 'academic'],
            ['name' => 'View Intakes', 'slug' => 'intakes.view', 'group' => 'academic'],
            ['name' => 'Manage Intakes', 'slug' => 'intakes.manage', 'group' => 'academic'],

            // Unit Registration
            ['name' => 'View All Registrations', 'slug' => 'registrations.view_all', 'group' => 'registrations'],
            ['name' => 'Manage Registrations', 'slug' => 'registrations.manage', 'group' => 'registrations'],
            ['name' => 'Register Own Units', 'slug' => 'registrations.register_own', 'group' => 'registrations'],

            // Attendance
            ['name' => 'View All Attendance', 'slug' => 'attendance.view_all', 'group' => 'attendance'],
            ['name' => 'View Own Attendance', 'slug' => 'attendance.view_own', 'group' => 'attendance'],
            ['name' => 'Record Attendance', 'slug' => 'attendance.record', 'group' => 'attendance'],

            // Assessments
            ['name' => 'View All Assessments', 'slug' => 'assessments.view_all', 'group' => 'assessments'],
            ['name' => 'View Own Assessments', 'slug' => 'assessments.view_own', 'group' => 'assessments'],
            ['name' => 'Manage Assessments', 'slug' => 'assessments.manage', 'group' => 'assessments'],

            // Examinations
            ['name' => 'View All Examinations', 'slug' => 'examinations.view_all', 'group' => 'examinations'],
            ['name' => 'Manage Examinations', 'slug' => 'examinations.manage', 'group' => 'examinations'],
            ['name' => 'Enter Examination Marks', 'slug' => 'examinations.enter_marks', 'group' => 'examinations'],
            ['name' => 'Approve Examination Results', 'slug' => 'examinations.approve_results', 'group' => 'examinations'],

            // Results
            ['name' => 'View All Results', 'slug' => 'results.view_all', 'group' => 'results'],
            ['name' => 'View Own Results', 'slug' => 'results.view_own', 'group' => 'results'],
            ['name' => 'Publish Results', 'slug' => 'results.publish', 'group' => 'results'],

            // Finance
            ['name' => 'View All Finance', 'slug' => 'finance.view_all', 'group' => 'finance'],
            ['name' => 'View Own Finance', 'slug' => 'finance.view_own', 'group' => 'finance'],
            ['name' => 'Manage Fee Structures', 'slug' => 'finance.manage_structures', 'group' => 'finance'],
            ['name' => 'Record Payment', 'slug' => 'finance.record_payment', 'group' => 'finance'],
            ['name' => 'Issue Receipt', 'slug' => 'finance.issue_receipt', 'group' => 'finance'],
            ['name' => 'Edit Transaction', 'slug' => 'finance.edit_transaction', 'group' => 'finance'],
            ['name' => 'View Financial Reports', 'slug' => 'finance.view_reports', 'group' => 'finance'],

            // Admissions
            ['name' => 'View Admissions', 'slug' => 'admissions.view', 'group' => 'admissions'],
            ['name' => 'Manage Admissions', 'slug' => 'admissions.manage', 'group' => 'admissions'],
            ['name' => 'Admit Students', 'slug' => 'admissions.admit', 'group' => 'admissions'],

            // Timetable
            ['name' => 'View Timetable', 'slug' => 'timetable.view', 'group' => 'timetable'],
            ['name' => 'Manage Timetable', 'slug' => 'timetable.manage', 'group' => 'timetable'],

            // Reports
            ['name' => 'Academic Reports', 'slug' => 'reports.academic', 'group' => 'reports'],
            ['name' => 'Financial Reports', 'slug' => 'reports.financial', 'group' => 'reports'],
            ['name' => 'Admissions Reports', 'slug' => 'reports.admissions', 'group' => 'reports'],

            // Audit
            ['name' => 'View Audit Logs', 'slug' => 'audit.view', 'group' => 'audit'],

            // Settings
            ['name' => 'Manage Settings', 'slug' => 'settings.manage', 'group' => 'settings'],
            ['name' => 'System Settings', 'slug' => 'settings.system', 'group' => 'settings'],
        ];

        foreach ($permissions as $permission) {
            Permission::updateOrCreate(['slug' => $permission['slug']], $permission);
        }

        // Attach permissions to roles
        $roles_permissions = [
            'super_admin' => Permission::pluck('slug')->toArray(),
            'admin' => [
                'users.view', 'users.create', 'users.update', 'users.delete', 'users.manage_roles',
                'students.view_all', 'students.create', 'students.update',
                'departments.view', 'departments.manage',
                'programs.view', 'programs.manage',
                'units.view', 'units.manage',
                'academic_years.view', 'academic_years.manage',
                'semesters.view', 'semesters.manage',
                'intakes.view', 'intakes.manage',
                'registrations.view_all', 'registrations.manage',
                'attendance.view_all',
                'assessments.view_all',
                'examinations.view_all', 'examinations.manage', 'examinations.approve_results',
                'results.view_all', 'results.publish',
                'finance.view_all', 'finance.manage_structures', 'finance.view_reports',
                'admissions.view', 'admissions.manage', 'admissions.admit',
                'timetable.view', 'timetable.manage',
                'reports.academic', 'reports.financial',
                'audit.view',
                'settings.manage'
            ],
            'registrar' => [
                'students.view_all', 'students.create', 'students.update',
                'departments.view',
                'programs.view', 'programs.manage',
                'units.view', 'units.manage',
                'academic_years.view', 'academic_years.manage',
                'semesters.view', 'semesters.manage',
                'intakes.view', 'intakes.manage',
                'registrations.view_all', 'registrations.manage', 'registrations.register_own',
                'attendance.view_all',
                'assessments.view_all',
                'examinations.view_all', 'examinations.manage', 'examinations.approve_results',
                'results.view_all', 'results.publish',
                'admissions.view',
                'timetable.view', 'timetable.manage',
                'reports.academic'
            ],
            'admissions_officer' => [
                'students.view_all', 'students.create',
                'departments.view',
                'programs.view',
                'admissions.view', 'admissions.manage', 'admissions.admit',
                'reports.admissions'
            ],
            'finance_officer' => [
                'students.view_all',
                'finance.view_all', 'finance.view_own', 'finance.manage_structures', 'finance.record_payment', 'finance.issue_receipt', 'finance.edit_transaction', 'finance.view_reports',
                'reports.financial'
            ],
            'teacher' => [
                'students.view_assigned',
                'departments.view',
                'programs.view',
                'units.view',
                'attendance.record',
                'assessments.manage',
                'examinations.enter_marks',
                'timetable.view'
            ],
            'student' => [
                'students.view_own', 'students.update_own_profile',
                'programs.view',
                'units.view',
                'registrations.register_own',
                'attendance.view_own',
                'assessments.view_own',
                'results.view_own',
                'finance.view_own',
                'timetable.view'
            ]
        ];

        foreach ($roles_permissions as $role_slug => $perms) {
            $role = Role::where('slug', $role_slug)->first();
            if ($role) {
                if ($role_slug === 'super_admin') {
                    $permissionIds = Permission::pluck('id')->toArray();
                } else {
                    $permissionIds = Permission::whereIn('slug', $perms)->pluck('id')->toArray();
                }
                $role->permissions()->sync($permissionIds);
            }
        }
    }
}
