<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('attendance_sessions')) {
            Schema::table('attendance_sessions', function (Blueprint $table) {
                if (! Schema::hasColumn('attendance_sessions', 'timetable_entry_id')) {
                    $table->foreignId('timetable_entry_id')->nullable()->after('teacher_assignment_id')->constrained('timetable_entries')->nullOnDelete();
                }
                if (! Schema::hasColumn('attendance_sessions', 'is_locked')) {
                    $table->boolean('is_locked')->default(false)->after('topic');
                }
                if (! Schema::hasColumn('attendance_sessions', 'locked_at')) {
                    $table->timestamp('locked_at')->nullable()->after('is_locked');
                }
                if (! Schema::hasColumn('attendance_sessions', 'locked_by')) {
                    $table->foreignId('locked_by')->nullable()->after('locked_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('attendance_sessions', 'unlocked_at')) {
                    $table->timestamp('unlocked_at')->nullable()->after('locked_by');
                }
                if (! Schema::hasColumn('attendance_sessions', 'unlocked_by')) {
                    $table->foreignId('unlocked_by')->nullable()->after('unlocked_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('attendance_sessions', 'lock_override_reason')) {
                    $table->string('lock_override_reason', 500)->nullable()->after('unlocked_by');
                }
                if (! Schema::hasColumn('attendance_sessions', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('lock_override_reason')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('attendance_sessions', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });

            try {
                Schema::table('attendance_sessions', function (Blueprint $table) {
                    $table->index(['teacher_assignment_id', 'session_date', 'start_time', 'end_time'], 'idx_s9_att_sess_window');
                    $table->index(['is_locked', 'session_date'], 'idx_s9_att_sess_locked');
                });
            } catch (Throwable) {
            }
        }

        if (Schema::hasTable('attendance_records')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                if (! Schema::hasColumn('attendance_records', 'marked_by')) {
                    $table->foreignId('marked_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('attendance_records', 'marked_at')) {
                    $table->timestamp('marked_at')->nullable()->after('marked_by');
                }
                if (! Schema::hasColumn('attendance_records', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('marked_at')->constrained('users')->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendance_records')) {
            Schema::table('attendance_records', function (Blueprint $table) {
                foreach (['marked_by', 'updated_by'] as $fk) {
                    if (Schema::hasColumn('attendance_records', $fk)) {
                        try {
                            $table->dropForeign([$fk]);
                        } catch (Throwable) {
                        }
                    }
                }
                $cols = array_values(array_filter(
                    ['marked_by', 'marked_at', 'updated_by'],
                    fn (string $c) => Schema::hasColumn('attendance_records', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('attendance_sessions')) {
            try {
                Schema::table('attendance_sessions', function (Blueprint $table) {
                    $table->dropIndex('idx_s9_att_sess_window');
                    $table->dropIndex('idx_s9_att_sess_locked');
                });
            } catch (Throwable) {
            }

            Schema::table('attendance_sessions', function (Blueprint $table) {
                foreach (['timetable_entry_id', 'locked_by', 'unlocked_by', 'created_by', 'updated_by'] as $fk) {
                    if (Schema::hasColumn('attendance_sessions', $fk)) {
                        try {
                            $table->dropForeign([$fk]);
                        } catch (Throwable) {
                        }
                    }
                }
                $cols = array_values(array_filter(
                    ['timetable_entry_id', 'is_locked', 'locked_at', 'locked_by', 'unlocked_at', 'unlocked_by', 'lock_override_reason', 'created_by', 'updated_by'],
                    fn (string $c) => Schema::hasColumn('attendance_sessions', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
