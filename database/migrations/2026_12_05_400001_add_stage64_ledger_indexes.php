<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (! Schema::hasIndex('invoices', 'idx_s64_invoices_student_status_date')) {
                    $table->index(['student_profile_id', 'status', 'issue_date'], 'idx_s64_invoices_student_status_date');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices')) {
            Schema::table('invoices', function (Blueprint $table) {
                if (Schema::hasIndex('invoices', 'idx_s64_invoices_student_status_date')) {
                    $table->dropIndex('idx_s64_invoices_student_status_date');
                }
            });
        }
    }
};
