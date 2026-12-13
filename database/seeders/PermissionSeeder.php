<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Seeder;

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
            // Intakes
            ['name' => 'View Intakes', 'slug' => 'intakes.view', 'group' => 'academic'],
            ['name' => 'Manage Intakes', 'slug' => 'intakes.manage', 'group' => 'academic'],

            // Teachers
            ['name' => 'View All Teachers', 'slug' => 'teachers.view_all', 'group' => 'teachers'],
            ['name' => 'Manage Teachers', 'slug' => 'teachers.manage', 'group' => 'teachers'],

            // Student Enrollments
            ['name' => 'View Student Enrollments', 'slug' => 'enrollments.view', 'group' => 'enrollments'],
            ['name' => 'Manage Student Enrollments', 'slug' => 'enrollments.manage', 'group' => 'enrollments'],

            // Classes & Cohorts
            ['name' => 'View Classes', 'slug' => 'classes.view', 'group' => 'classes'],
            ['name' => 'Manage Classes', 'slug' => 'classes.manage', 'group' => 'classes'],

            // Teacher Assignments
            ['name' => 'View Teacher Assignments', 'slug' => 'teacher_assignments.view', 'group' => 'teacher_assignments'],
            ['name' => 'Manage Teacher Assignments', 'slug' => 'teacher_assignments.manage', 'group' => 'teacher_assignments'],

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
            ['name' => 'Manage Student Financial Accounts', 'slug' => 'finance.manage_accounts', 'group' => 'finance'],
            ['name' => 'Manage Invoices', 'slug' => 'finance.manage_invoices', 'group' => 'finance'],
            ['name' => 'Record Payment', 'slug' => 'finance.record_payment', 'group' => 'finance'],
            ['name' => 'Issue Receipt', 'slug' => 'finance.issue_receipt', 'group' => 'finance'],
            ['name' => 'Edit Transaction', 'slug' => 'finance.edit_transaction', 'group' => 'finance'],
            ['name' => 'Process Refund', 'slug' => 'finance.process_refund', 'group' => 'finance'],
            ['name' => 'Perform Financial Adjustments', 'slug' => 'finance.perform_adjustments', 'group' => 'finance'],
            ['name' => 'View Financial Reports', 'slug' => 'finance.view_reports', 'group' => 'finance'],
            ['name' => 'Reconcile External Transactions', 'slug' => 'finance.reconcile', 'group' => 'finance'],
            ['name' => 'Import Bank Statements', 'slug' => 'finance.import_statements', 'group' => 'finance'],
            ['name' => 'Verify Provider Payments', 'slug' => 'finance.verify_payments', 'group' => 'finance'],

            // Admissions
            ['name' => 'View Admissions', 'slug' => 'admissions.view', 'group' => 'admissions'],
            ['name' => 'Manage Admissions', 'slug' => 'admissions.manage', 'group' => 'admissions'],
            ['name' => 'Admit Students', 'slug' => 'admissions.admit', 'group' => 'admissions'],

            // Timetable & Rooms (Stage 5 & Stage 9 aligned)
            ['name' => 'View Timetable', 'slug' => 'timetable.view', 'group' => 'timetable'],
            ['name' => 'Manage Timetable', 'slug' => 'timetable.manage', 'group' => 'timetable'],
            ['name' => 'Publish Timetable', 'slug' => 'timetable.publish', 'group' => 'timetable'],
            ['name' => 'Manage Rooms', 'slug' => 'rooms.manage', 'group' => 'timetable'],

            // Notifications & Communications (Stage 9)
            ['name' => 'Manage Notification Templates', 'slug' => 'notifications.manage_templates', 'group' => 'notifications'],
            ['name' => 'Send Announcements & Broadcasts', 'slug' => 'notifications.broadcast', 'group' => 'notifications'],
            ['name' => 'View Notification Delivery Logs', 'slug' => 'notifications.view_deliveries', 'group' => 'notifications'],

            // Documents
            ['name' => 'View All Documents', 'slug' => 'documents.view_all', 'group' => 'documents'],
            ['name' => 'Manage Documents', 'slug' => 'documents.manage', 'group' => 'documents'],
            ['name' => 'Verify Documents', 'slug' => 'documents.verify', 'group' => 'documents'],
            ['name' => 'Delete Documents', 'slug' => 'documents.delete', 'group' => 'documents'],

            // Legacy/Phase-Aligned Academic, Exam, Grading & Report Slugs (Stage 5 Slug Drift Resolution)
            ['name' => 'Delete Students', 'slug' => 'students.delete', 'group' => 'students'],
            ['name' => 'Take Attendance', 'slug' => 'attendance.take', 'group' => 'attendance'],
            ['name' => 'Override Attendance Lock', 'slug' => 'attendance.override_lock', 'group' => 'attendance'],
            ['name' => 'Create Assessments', 'slug' => 'assessments.create', 'group' => 'assessments'],
            ['name' => 'Update Assessments', 'slug' => 'assessments.update', 'group' => 'assessments'],
            ['name' => 'Score All Assessments', 'slug' => 'assessments.score_all', 'group' => 'assessments'],
            ['name' => 'Override Assessment Lock', 'slug' => 'assessment.override_lock', 'group' => 'assessments'],
            ['name' => 'View Exams', 'slug' => 'exams.view', 'group' => 'examinations'],
            ['name' => 'View All Exams', 'slug' => 'exams.view_all', 'group' => 'examinations'],
            ['name' => 'Manage Exam Periods', 'slug' => 'exams.manage_periods', 'group' => 'examinations'],
            ['name' => 'Manage Exam Papers', 'slug' => 'exams.manage_papers', 'group' => 'examinations'],
            ['name' => 'Enter Exam Marks', 'slug' => 'exams.enter_marks', 'group' => 'examinations'],
            ['name' => 'Override Examination Lock', 'slug' => 'examination.override_lock', 'group' => 'examinations'],
            ['name' => 'View Grading Schemes', 'slug' => 'grading_schemes.view', 'group' => 'results'],
            ['name' => 'Manage Grading Schemes', 'slug' => 'grading_schemes.manage', 'group' => 'results'],
            ['name' => 'Process Results', 'slug' => 'results.process', 'group' => 'results'],
            ['name' => 'Approve Results', 'slug' => 'results.approve', 'group' => 'results'],
            ['name' => 'Freeze Results', 'slug' => 'results.freeze', 'group' => 'results'],
            ['name' => 'Override Results Lock', 'slug' => 'results.override_lock', 'group' => 'results'],

            // Reports
            ['name' => 'Academic Reports', 'slug' => 'reports.academic', 'group' => 'reports'],
            ['name' => 'Financial Reports', 'slug' => 'reports.financial', 'group' => 'reports'],
            ['name' => 'Admissions Reports', 'slug' => 'reports.admissions', 'group' => 'reports'],
            ['name' => 'View Academic Reports', 'slug' => 'reports.view_academic', 'group' => 'reports'],
            ['name' => 'View Finance Reports', 'slug' => 'reports.view_finance', 'group' => 'reports'],
            ['name' => 'View Admissions Reports', 'slug' => 'reports.view_admissions', 'group' => 'reports'],
            ['name' => 'Export Reports', 'slug' => 'reports.export', 'group' => 'reports'],

            // Audit
            ['name' => 'View Audit Logs', 'slug' => 'audit.view', 'group' => 'audit'],

            // Settings
            ['name' => 'View Settings', 'slug' => 'settings.view', 'group' => 'settings'],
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
                'teachers.view_all', 'teachers.manage',
                'enrollments.view', 'enrollments.manage',
                'departments.view', 'departments.manage',
                'programs.view', 'programs.manage',
                'units.view', 'units.manage',
                'academic_years.view', 'academic_years.manage',
                'semesters.view', 'semesters.manage',
                'intakes.view', 'intakes.manage',
                'classes.view', 'classes.manage',
                'teacher_assignments.view', 'teacher_assignments.manage',
                'registrations.view_all', 'registrations.manage',
                'attendance.view_all', 'attendance.take', 'attendance.override_lock',
                'assessments.view_all', 'assessments.create', 'assessments.update', 'assessments.score_all', 'assessment.override_lock',
                'examinations.view_all', 'examinations.manage', 'examinations.approve_results',
                'exams.view', 'exams.view_all', 'exams.manage_periods', 'exams.manage_papers', 'exams.enter_marks', 'examination.override_lock',
                'grading_schemes.view', 'grading_schemes.manage',
                'results.view_all', 'results.process', 'results.approve', 'results.publish', 'results.freeze', 'results.override_lock',
                'finance.view_all', 'finance.manage_structures', 'finance.manage_accounts', 'finance.view_reports',
                'admissions.view', 'admissions.manage', 'admissions.admit',
                'timetable.view', 'timetable.manage', 'timetable.publish', 'rooms.manage',
                'notifications.manage_templates', 'notifications.broadcast', 'notifications.view_deliveries',
                'documents.view_all', 'documents.manage', 'documents.verify', 'documents.delete',
                'reports.academic', 'reports.financial', 'reports.view_academic', 'reports.view_finance', 'reports.view_admissions', 'reports.export',
                'audit.view',
                'settings.view', 'settings.manage',
            ],
            'registrar' => [
                'students.view_all', 'students.create', 'students.update',
                'teachers.view_all',
                'enrollments.view', 'enrollments.manage',
                'departments.view',
                'programs.view', 'programs.manage',
                'units.view', 'units.manage',
                'academic_years.view', 'academic_years.manage',
                'semesters.view', 'semesters.manage',
                'intakes.view', 'intakes.manage',
                'classes.view', 'classes.manage',
                'teacher_assignments.view', 'teacher_assignments.manage',
                'registrations.view_all', 'registrations.manage', 'registrations.register_own',
                'attendance.view_all',
                'assessments.view_all',
                'examinations.view_all', 'examinations.manage', 'examinations.approve_results',
                'exams.view', 'exams.view_all', 'exams.manage_periods', 'exams.manage_papers',
                'grading_schemes.view',
                'results.view_all', 'results.process', 'results.approve', 'results.publish',
                'admissions.view',
                'timetable.view', 'timetable.manage', 'timetable.publish', 'rooms.manage',
                'notifications.broadcast',
                'documents.view_all', 'documents.manage', 'documents.verify', 'documents.delete',
                'reports.academic', 'reports.view_academic', 'reports.view_admissions', 'reports.export',
            ],
            'admissions_officer' => [
                'students.view_all', 'students.create',
                'enrollments.view',
                'departments.view',
                'programs.view',
                'admissions.view', 'admissions.manage', 'admissions.admit',
                'reports.admissions', 'reports.view_admissions', 'reports.export',
            ],
            'finance_officer' => [
                'students.view_all',
                'enrollments.view',
                'finance.view_all',
                'finance.manage_structures',
                'finance.manage_accounts',
                'finance.manage_invoices',
                'finance.record_payment',
                'finance.issue_receipt',
                'finance.edit_transaction',
                'finance.process_refund',
                'finance.perform_adjustments',
                'finance.view_reports',
                'finance.reconcile',
                'finance.import_statements',
                'finance.verify_payments',
                'reports.financial',
                'reports.view_finance',
                'reports.export',
            ],
            'teacher' => [
                'students.view_assigned',
                'departments.view',
                'programs.view',
                'units.view',
                'classes.view',
                'attendance.record',
                'assessments.manage',
                'examinations.enter_marks',
                'timetable.view',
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
                'timetable.view',
            ],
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
