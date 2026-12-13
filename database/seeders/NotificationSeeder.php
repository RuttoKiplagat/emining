<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Notifications\AmsDatabaseNotification;
use Illuminate\Database\Seeder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;

class NotificationSeeder extends Seeder
{
    /**
     * Seed realistic, role-specific database notifications for all seven system roles.
     * Idempotent via meta.seed_key check so re-running never creates duplicate records.
     */
    public function run(): void
    {
        $roleBlueprints = [
            'super_admin' => [
                [
                    'seed_key' => 's22_super_admin_security_policy',
                    'title' => 'Security Policy Review Scheduled',
                    'message' => 'Quarterly audit of system settings, password policies, and role privilege boundaries is due this week.',
                    'category' => 'security',
                    'action_url' => '/settings',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 2,
                ],
                [
                    'seed_key' => 's22_super_admin_audit_summary',
                    'title' => 'Weekly Audit Log Digest Ready',
                    'message' => 'Authentication and user-management activity logs have been archived and are available for review.',
                    'category' => 'system',
                    'action_url' => '/audit-logs',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 10,
                ],
                [
                    'seed_key' => 's22_super_admin_roles_verified',
                    'title' => 'RBAC Configuration Verified',
                    'message' => 'All seven institutional roles and system permissions are active and synchronized.',
                    'category' => 'system',
                    'action_url' => '/roles',
                    'severity' => 'success',
                    'read' => true,
                    'hours_ago' => 48,
                ],
            ],
            'admin' => [
                [
                    'seed_key' => 's22_admin_onboarding_review',
                    'title' => 'New Staff & Student Accounts Provisioned',
                    'message' => 'Recent user accounts require verification of assigned roles and department mappings.',
                    'category' => 'system',
                    'action_url' => '/users',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 3,
                ],
                [
                    'seed_key' => 's22_admin_calendar_active',
                    'title' => 'Current Academic Calendar Active',
                    'message' => 'Semester dates and intake schedules are active across all departments and programs.',
                    'category' => 'academic',
                    'action_url' => '/academic-years',
                    'severity' => 'success',
                    'read' => false,
                    'hours_ago' => 14,
                ],
                [
                    'seed_key' => 's22_admin_settings_saved',
                    'title' => 'Institutional Configuration Confirmed',
                    'message' => 'Core institute contact and academic governance settings are up to date.',
                    'category' => 'system',
                    'action_url' => '/settings',
                    'severity' => 'info',
                    'read' => true,
                    'hours_ago' => 72,
                ],
            ],
            'registrar' => [
                [
                    'seed_key' => 's22_registrar_pending_regs',
                    'title' => 'Unit Registrations Awaiting Approval',
                    'message' => 'Student semester unit registrations have been submitted and are ready for Registrar review.',
                    'category' => 'registration',
                    'action_url' => '/registrations',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 1,
                ],
                [
                    'seed_key' => 's22_registrar_timetable_open',
                    'title' => 'Semester Timetable Coordination',
                    'message' => 'Confirm scheduled unit sessions and timetable entries ahead of semester commencement.',
                    'category' => 'academic',
                    'action_url' => '/timetable',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 12,
                ],
                [
                    'seed_key' => 's22_registrar_catalog_synced',
                    'title' => 'Academic Program Catalog Verified',
                    'message' => 'Departments, programs, and credit-hour unit structures have been verified for the active year.',
                    'category' => 'academic',
                    'action_url' => '/programs',
                    'severity' => 'success',
                    'read' => true,
                    'hours_ago' => 60,
                ],
            ],
            'admissions_officer' => [
                [
                    'seed_key' => 's22_admissions_pending_apps',
                    'title' => 'New Admission Applications Received',
                    'message' => 'Prospective student applications are awaiting document review and eligibility screening.',
                    'category' => 'admissions',
                    'action_url' => '/admissions',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 2,
                ],
                [
                    'seed_key' => 's22_admissions_intake_open',
                    'title' => 'Current Intake Admissions Window Open',
                    'message' => 'Online admission applications remain open for active diploma and certificate programs.',
                    'category' => 'admissions',
                    'action_url' => '/programs',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 18,
                ],
                [
                    'seed_key' => 's22_admissions_roster_updated',
                    'title' => 'Admitted Student Roster Synchronized',
                    'message' => 'Approved applicants have been provisioned in the student directory.',
                    'category' => 'admissions',
                    'action_url' => '/students',
                    'severity' => 'success',
                    'read' => true,
                    'hours_ago' => 54,
                ],
            ],
            'finance_officer' => [
                [
                    'seed_key' => 's22_finance_payment_batch',
                    'title' => 'Student Fee Payments Posted',
                    'message' => 'Recent tuition fee payments have been recorded and require ledger reconciliation.',
                    'category' => 'finance',
                    'action_url' => '/finance',
                    'severity' => 'success',
                    'read' => false,
                    'hours_ago' => 1,
                ],
                [
                    'seed_key' => 's22_finance_balance_reminder',
                    'title' => 'Fee Balance Follow-Up Reminder',
                    'message' => 'Review active student fee accounts with outstanding semester balances before examination clearance.',
                    'category' => 'finance',
                    'action_url' => '/finance',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 9,
                ],
                [
                    'seed_key' => 's22_finance_structures_ready',
                    'title' => 'Semester Fee Structures Published',
                    'message' => 'Approved tuition and institutional fee structures are active for current student billing.',
                    'category' => 'finance',
                    'action_url' => '/finance',
                    'severity' => 'info',
                    'read' => true,
                    'hours_ago' => 70,
                ],
            ],
            'teacher' => [
                [
                    'seed_key' => 's22_teacher_class_schedule',
                    'title' => 'Semester Teaching Schedule Published',
                    'message' => 'Your assigned classes and weekly lecture timetable are available for the current semester.',
                    'category' => 'teaching',
                    'action_url' => '/teacher/responsibilities',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 3,
                ],
                [
                    'seed_key' => 's22_teacher_assessment_deadline',
                    'title' => 'Continuous Assessment Entry Window',
                    'message' => 'Please prepare and submit continuous assessment scores for your assigned units before semester lock.',
                    'category' => 'academic',
                    'action_url' => '/teacher/academic-records',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 16,
                ],
                [
                    'seed_key' => 's22_teacher_roster_ready',
                    'title' => 'Assigned Class Roster Updated',
                    'message' => 'Enrolled student rosters for your department units have been synchronized.',
                    'category' => 'teaching',
                    'action_url' => '/teacher/students',
                    'severity' => 'success',
                    'read' => true,
                    'hours_ago' => 50,
                ],
            ],
            'student' => [
                [
                    'seed_key' => 's22_student_unit_reg_open',
                    'title' => 'Semester Unit Registration Open',
                    'message' => 'Verify and submit your semester unit selections before the registration deadline.',
                    'category' => 'academic',
                    'action_url' => '/my-units',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 2,
                ],
                [
                    'seed_key' => 's22_student_fee_statement',
                    'title' => 'Semester Fee Statement Updated',
                    'message' => 'Your current tuition billing and payment history have been updated on your student fee ledger.',
                    'category' => 'finance',
                    'action_url' => '/my-fees',
                    'severity' => 'warning',
                    'read' => false,
                    'hours_ago' => 8,
                ],
                [
                    'seed_key' => 's22_student_exam_schedule',
                    'title' => 'Examination & Coursework Notice',
                    'message' => 'Ensure your attendance and coursework assessments are up to date ahead of upcoming end-of-semester examinations.',
                    'category' => 'examinations',
                    'action_url' => '/academic-records',
                    'severity' => 'info',
                    'read' => false,
                    'hours_ago' => 20,
                ],
                [
                    'seed_key' => 's22_student_timetable_live',
                    'title' => 'Personal Class Timetable Available',
                    'message' => 'Your weekly lecture schedule has been published in the Student Portal.',
                    'category' => 'academic',
                    'action_url' => '/my-timetable',
                    'severity' => 'success',
                    'read' => true,
                    'hours_ago' => 64,
                ],
            ],
        ];

        foreach ($roleBlueprints as $roleSlug => $items) {
            $users = User::query()
                ->where('is_active', true)
                ->whereHas('roles', fn ($q) => $q->where('slug', $roleSlug))
                ->get();

            foreach ($users as $user) {
                $existingKeys = $user->notifications()
                    ->get()
                    ->map(fn (DatabaseNotification $n) => $n->data['meta']['seed_key'] ?? null)
                    ->filter()
                    ->all();

                foreach ($items as $item) {
                    if (in_array($item['seed_key'], $existingKeys, true)) {
                        continue;
                    }

                    $timestamp = now()->subHours($item['hours_ago']);
                    $notification = new AmsDatabaseNotification(
                        title: $item['title'],
                        message: $item['message'],
                        category: $item['category'],
                        actionUrl: $item['action_url'],
                        severity: $item['severity'],
                        meta: ['seed_key' => $item['seed_key'], 'role' => $roleSlug]
                    );

                    DatabaseNotification::create([
                        'id' => (string) Str::uuid(),
                        'type' => AmsDatabaseNotification::class,
                        'notifiable_type' => User::class,
                        'notifiable_id' => $user->id,
                        'data' => $notification->toDatabase($user),
                        'read_at' => $item['read'] ? $timestamp->copy()->addMinutes(30) : null,
                        'created_at' => $timestamp,
                        'updated_at' => $timestamp,
                    ]);
                }
            }
        }
    }
}
