<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive Stage 10 performance indexes and monetary column precision harmonization.
     * Strictly non-destructive and safe on both MariaDB/MySQL and SQLite.
     */
    public function up(): void
    {
        $indexPlan = [
            'settings' => [
                ['columns' => ['key'], 'name' => 'idx_settings_key'],
            ],
            'invoices' => [
                ['columns' => ['academic_year_id', 'semester_id', 'status'], 'name' => 'idx_invoices_ay_sem_status'],
                ['columns' => ['status', 'created_at'], 'name' => 'idx_invoices_status_created'],
            ],
            'student_accounts' => [
                ['columns' => ['balance'], 'name' => 'idx_student_accounts_balance'],
                ['columns' => ['credit_balance'], 'name' => 'idx_student_accounts_credit_balance'],
            ],
            'mpesa_transactions' => [
                ['columns' => ['status', 'created_at'], 'name' => 'idx_mpesa_tx_status_created'],
                ['columns' => ['reconciliation_status', 'created_at'], 'name' => 'idx_mpesa_tx_recon_created'],
            ],
            'class_student' => [
                ['columns' => ['class_group_id', 'status', 'student_profile_id'], 'name' => 'idx_class_student_grp_status_stu'],
            ],
            'unit_registrations' => [
                ['columns' => ['status', 'submitted_at'], 'name' => 'idx_unit_regs_status_submitted'],
                ['columns' => ['student_profile_id', 'status'], 'name' => 'idx_unit_regs_student_status'],
            ],
            'attendance_records' => [
                ['columns' => ['attendance_session_id', 'status'], 'name' => 'idx_att_records_session_status'],
            ],
            'attendance_sessions' => [
                ['columns' => ['session_date'], 'name' => 'idx_att_sessions_date'],
            ],
            'student_profiles' => [
                ['columns' => ['program_id', 'intake_id', 'status'], 'name' => 'idx_student_profiles_prog_intake_status'],
            ],
            'student_unit_results' => [
                ['columns' => ['unit_id', 'semester_id', 'is_published'], 'name' => 'idx_unit_results_unit_sem_pub'],
            ],
            'notifications' => [
                ['columns' => ['notifiable_type', 'notifiable_id', 'created_at'], 'name' => 'idx_notifications_notifiable_created'],
            ],
            'audit_logs' => [
                ['columns' => ['user_id', 'created_at'], 'name' => 'idx_audit_logs_user_created'],
                ['columns' => ['action', 'created_at'], 'name' => 'idx_audit_logs_action_created'],
            ],
            'users' => [
                ['columns' => ['locked_until'], 'name' => 'idx_users_locked_until'],
            ],
            'assessments' => [
                ['columns' => ['status', 'due_date'], 'name' => 'idx_assessments_status_due'],
            ],
            'announcements' => [
                ['columns' => ['status', 'published_at'], 'name' => 'idx_announcements_status_pub'],
            ],
        ];

        foreach ($indexPlan as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($indexes as $def) {
                $columnsExist = true;
                foreach ($def['columns'] as $col) {
                    if (! Schema::hasColumn($tableName, $col)) {
                        $columnsExist = false;
                        break;
                    }
                }

                if (! $columnsExist || Schema::hasIndex($tableName, $def['name'])) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($def): void {
                    $table->index($def['columns'], $def['name']);
                });
            }
        }

        // Harmonize legacy DECIMAL(10,2) monetary columns to DECIMAL(12,2) on MySQL/MariaDB
        // to match payments.amount and student_accounts.credit_balance without losing any data.
        $driver = DB::getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            if (Schema::hasTable('fee_structures') && Schema::hasColumn('fee_structures', 'amount')) {
                DB::statement('ALTER TABLE fee_structures MODIFY amount DECIMAL(12,2) NOT NULL DEFAULT 0.00');
            }
            if (Schema::hasTable('student_accounts')) {
                if (Schema::hasColumn('student_accounts', 'total_billed')) {
                    DB::statement('ALTER TABLE student_accounts MODIFY total_billed DECIMAL(12,2) NOT NULL DEFAULT 0.00');
                }
                if (Schema::hasColumn('student_accounts', 'total_paid')) {
                    DB::statement('ALTER TABLE student_accounts MODIFY total_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00');
                }
                if (Schema::hasColumn('student_accounts', 'balance')) {
                    DB::statement('ALTER TABLE student_accounts MODIFY balance DECIMAL(12,2) NOT NULL DEFAULT 0.00');
                }
            }
            if (Schema::hasTable('invoices')) {
                if (Schema::hasColumn('invoices', 'amount')) {
                    DB::statement('ALTER TABLE invoices MODIFY amount DECIMAL(12,2) NOT NULL DEFAULT 0.00');
                }
                if (Schema::hasColumn('invoices', 'amount_paid')) {
                    DB::statement('ALTER TABLE invoices MODIFY amount_paid DECIMAL(12,2) NOT NULL DEFAULT 0.00');
                }
            }
        }
    }

    public function down(): void
    {
        $dropPlan = [
            'settings' => ['idx_settings_key'],
            'invoices' => ['idx_invoices_ay_sem_status', 'idx_invoices_status_created'],
            'student_accounts' => ['idx_student_accounts_balance', 'idx_student_accounts_credit_balance'],
            'mpesa_transactions' => ['idx_mpesa_tx_status_created', 'idx_mpesa_tx_recon_created'],
            'class_student' => ['idx_class_student_grp_status_stu'],
            'unit_registrations' => ['idx_unit_regs_status_submitted', 'idx_unit_regs_student_status'],
            'attendance_records' => ['idx_att_records_session_status'],
            'attendance_sessions' => ['idx_att_sessions_date'],
            'student_profiles' => ['idx_student_profiles_prog_intake_status'],
            'student_unit_results' => ['idx_unit_results_unit_sem_pub'],
            'notifications' => ['idx_notifications_notifiable_created'],
            'audit_logs' => ['idx_audit_logs_user_created', 'idx_audit_logs_action_created'],
            'users' => ['idx_users_locked_until'],
            'assessments' => ['idx_assessments_status_due'],
            'announcements' => ['idx_announcements_status_pub'],
        ];

        foreach ($dropPlan as $tableName => $indexNames) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            foreach ($indexNames as $name) {
                if (Schema::hasIndex($tableName, $name)) {
                    Schema::table($tableName, function (Blueprint $table) use ($name): void {
                        $table->dropIndex($name);
                    });
                }
            }
        }
    }
};
