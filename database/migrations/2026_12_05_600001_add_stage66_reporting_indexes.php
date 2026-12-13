<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (! Schema::hasIndex('invoices', 'idx_s66_invoices_status_issue')) {
                    $table->index(['status', 'issue_date'], 'idx_s66_invoices_status_issue');
                }
                if (! Schema::hasIndex('invoices', 'idx_s66_invoices_scope_status')) {
                    $table->index(['program_id', 'academic_year_id', 'semester_id', 'status'], 'idx_s66_invoices_scope_status');
                }
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasIndex('payments', 'idx_s66_payments_status_date')) {
                    $table->index(['status', 'payment_date'], 'idx_s66_payments_status_date');
                }
                if (! Schema::hasIndex('payments', 'idx_s66_payments_method_status_date')) {
                    $table->index(['payment_method', 'status', 'payment_date'], 'idx_s66_payments_method_status_date');
                }
                if (! Schema::hasIndex('payments', 'idx_s66_payments_verif_status')) {
                    $table->index(['verification_status', 'status'], 'idx_s66_payments_verif_status');
                }
                if (! Schema::hasIndex('payments', 'idx_s66_payments_status_unalloc')) {
                    $table->index(['status', 'unallocated_amount'], 'idx_s66_payments_status_unalloc');
                }
            });
        }

        if (Schema::hasTable('payment_allocations')) {
            Schema::table('payment_allocations', function (Blueprint $table) {
                if (! Schema::hasIndex('payment_allocations', 'idx_s66_alloc_date')) {
                    $table->index('allocated_at', 'idx_s66_alloc_date');
                }
            });
        }

        if (Schema::hasTable('mpesa_transactions')) {
            Schema::table('mpesa_transactions', function (Blueprint $table) {
                if (! Schema::hasIndex('mpesa_transactions', 'idx_s66_mpesa_mode_status_date')) {
                    $table->index(['transaction_mode', 'status', 'created_at'], 'idx_s66_mpesa_mode_status_date');
                }
            });
        }

        if (Schema::hasTable('bank_statement_lines')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                if (! Schema::hasIndex('bank_statement_lines', 'idx_s66_bank_lines_import_status')) {
                    $table->index(['bank_statement_import_id', 'reconciliation_status'], 'idx_s66_bank_lines_import_status');
                }
            });
        }

        $this->syncFinanceExportPermission();
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_statement_lines')) {
            Schema::table('bank_statement_lines', function (Blueprint $table) {
                if (Schema::hasIndex('bank_statement_lines', 'idx_s66_bank_lines_import_status')) {
                    $table->dropIndex('idx_s66_bank_lines_import_status');
                }
            });
        }

        if (Schema::hasTable('mpesa_transactions')) {
            Schema::table('mpesa_transactions', function (Blueprint $table) {
                if (Schema::hasIndex('mpesa_transactions', 'idx_s66_mpesa_mode_status_date')) {
                    $table->dropIndex('idx_s66_mpesa_mode_status_date');
                }
            });
        }

        if (Schema::hasTable('payment_allocations')) {
            Schema::table('payment_allocations', function (Blueprint $table) {
                if (Schema::hasIndex('payment_allocations', 'idx_s66_alloc_date')) {
                    $table->dropIndex('idx_s66_alloc_date');
                }
            });
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                foreach ([
                    'idx_s66_payments_status_unalloc',
                    'idx_s66_payments_verif_status',
                    'idx_s66_payments_method_status_date',
                    'idx_s66_payments_status_date',
                ] as $idx) {
                    if (Schema::hasIndex('payments', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });
        }

        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                foreach (['idx_s66_invoices_scope_status', 'idx_s66_invoices_status_issue'] as $idx) {
                    if (Schema::hasIndex('invoices', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
            });
        }
    }

    private function syncFinanceExportPermission(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $now = now();
        $exportPerm = DB::table('permissions')->where('slug', 'reports.export')->first();
        if (! $exportPerm) {
            $exportPermId = DB::table('permissions')->insertGetId([
                'name' => 'Export Reports',
                'slug' => 'reports.export',
                'group' => 'reports',
                'description' => 'Export institutional reports',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            $exportPermId = $exportPerm->id;
        }

        $roleIds = DB::table('roles')
            ->whereIn('slug', ['finance_officer', 'admin', 'super_admin'])
            ->pluck('id')
            ->all();

        foreach ($roleIds as $roleId) {
            $exists = DB::table('permission_role')
                ->where('role_id', $roleId)
                ->where('permission_id', $exportPermId)
                ->exists();
            if (! $exists) {
                DB::table('permission_role')->insert([
                    'role_id' => $roleId,
                    'permission_id' => $exportPermId,
                ]);
            }
        }
    }
};
