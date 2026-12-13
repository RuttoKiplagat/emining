<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('teacher_assignments')) {
            return;
        }

        if (! Schema::hasColumn('teacher_assignments', 'updated_by')) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->foreignId('updated_by')
                    ->nullable()
                    ->after('assigned_by')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }

        $indexes = collect(Schema::getIndexes('teacher_assignments'))->pluck('name')->all();

        if (! in_array('idx_s53_ta_period_status', $indexes, true)) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->index(['academic_year_id', 'semester_id', 'status'], 'idx_s53_ta_period_status');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('teacher_assignments')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('teacher_assignments'))->pluck('name')->all();

        if (in_array('idx_s53_ta_period_status', $indexes, true)) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->dropIndex('idx_s53_ta_period_status');
            });
        }

        if (Schema::hasColumn('teacher_assignments', 'updated_by')) {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->dropConstrainedForeignId('updated_by');
            });
        }
    }
};
