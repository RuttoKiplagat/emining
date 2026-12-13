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
        if (! Schema::hasTable('teacher_assignments')) {
            return;
        }

        Schema::table('teacher_assignments', function (Blueprint $table) {
            if (! Schema::hasColumn('teacher_assignments', 'status')) {
                $table->string('status', 20)->default('active')->after('semester_id');
            }
            if (! Schema::hasColumn('teacher_assignments', 'notes')) {
                $table->text('notes')->nullable()->after('status');
            }
            if (! Schema::hasColumn('teacher_assignments', 'assigned_by')) {
                $table->foreignId('assigned_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('teacher_assignments', 'deactivated_at')) {
                $table->timestamp('deactivated_at')->nullable()->after('assigned_by');
            }
            if (! Schema::hasColumn('teacher_assignments', 'active_slot_key')) {
                $table->string('active_slot_key', 120)->nullable()->after('deactivated_at');
            }
            if (! Schema::hasColumn('teacher_assignments', 'deleted_at')) {
                $table->softDeletes();
            }
        });

        // Backfill active_slot_key on all pre-existing active rows so uniqueness is immediately enforced
        $rows = DB::table('teacher_assignments')->whereNull('active_slot_key')->get();
        foreach ($rows as $row) {
            $status = strtolower((string) ($row->status ?? 'active'));
            if ($status === 'active' && $row->deleted_at === null) {
                DB::table('teacher_assignments')
                    ->where('id', $row->id)
                    ->update([
                        'status' => 'active',
                        'active_slot_key' => "{$row->unit_id}:{$row->class_group_id}:{$row->academic_year_id}:{$row->semester_id}",
                    ]);
            }
        }

        // Add non-unique backing index FIRST so MySQL/MariaDB FKs on unit_id stay indexed when dropping legacy unique index
        try {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->index(['unit_id', 'class_group_id', 'academic_year_id', 'semester_id'], 'idx_s5_ta_slot_lookup');
            });
        } catch (Throwable) {
            // Index already exists
        }

        try {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->dropUnique('teacher_assignments_unique_assignment');
            });
        } catch (Throwable) {
            // Legacy unique already dropped
        }

        try {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->unique('active_slot_key', 'uq_s5_ta_active_slot');
                $table->index(['teacher_profile_id', 'status'], 'idx_s5_ta_teacher_status');
            });
        } catch (Throwable) {
            // Indexes already exist
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('teacher_assignments')) {
            return;
        }

        try {
            Schema::table('teacher_assignments', function (Blueprint $table) {
                $table->dropUnique('uq_s5_ta_active_slot');
                $table->dropIndex('idx_s5_ta_teacher_status');
            });
        } catch (Throwable) {
        }

        Schema::table('teacher_assignments', function (Blueprint $table) {
            if (Schema::hasColumn('teacher_assignments', 'assigned_by')) {
                $table->dropConstrainedForeignId('assigned_by');
            }
            foreach (['status', 'notes', 'deactivated_at', 'active_slot_key', 'deleted_at'] as $col) {
                if (Schema::hasColumn('teacher_assignments', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
