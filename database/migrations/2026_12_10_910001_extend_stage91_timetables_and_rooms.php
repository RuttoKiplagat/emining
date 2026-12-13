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
        if (Schema::hasTable('rooms')) {
            Schema::table('rooms', function (Blueprint $table) {
                if (! Schema::hasColumn('rooms', 'code')) {
                    $table->string('code', 40)->nullable()->after('name');
                }
                if (! Schema::hasColumn('rooms', 'building')) {
                    $table->string('building', 120)->nullable()->after('type');
                }
                if (! Schema::hasColumn('rooms', 'floor')) {
                    $table->string('floor', 50)->nullable()->after('building');
                }
                if (! Schema::hasColumn('rooms', 'description')) {
                    $table->text('description')->nullable()->after('floor');
                }
                if (! Schema::hasColumn('rooms', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('is_active')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('rooms', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });
        }

        if (Schema::hasTable('timetable_entries')) {
            Schema::table('timetable_entries', function (Blueprint $table) {
                if (! Schema::hasColumn('timetable_entries', 'status')) {
                    $table->string('status', 20)->default('published')->after('type');
                }
                if (! Schema::hasColumn('timetable_entries', 'published_at')) {
                    $table->timestamp('published_at')->nullable()->after('status');
                }
                if (! Schema::hasColumn('timetable_entries', 'published_by')) {
                    $table->foreignId('published_by')->nullable()->after('published_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('timetable_entries', 'notes')) {
                    $table->string('notes', 500)->nullable()->after('published_by');
                }
                if (! Schema::hasColumn('timetable_entries', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('timetable_entries', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });

            // Backfill legacy rows to published with published_at preserved safely
            DB::table('timetable_entries')
                ->whereNull('status')
                ->update(['status' => 'published']);

            try {
                Schema::table('timetable_entries', function (Blueprint $table) {
                    $table->index(['room_id', 'day_of_week', 'start_time', 'end_time'], 'idx_s9_tt_room_day_time');
                    $table->index(['status', 'day_of_week', 'start_time'], 'idx_s9_tt_status_day');
                });
            } catch (Throwable) {
                // Index already exists
            }
        }

        if (! Schema::hasTable('teacher_availabilities')) {
            Schema::create('teacher_availabilities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('teacher_profile_id')->constrained('teacher_profiles')->cascadeOnDelete();
                $table->foreignId('academic_year_id')->nullable()->constrained('academic_years')->nullOnDelete();
                $table->foreignId('semester_id')->nullable()->constrained('semesters')->nullOnDelete();
                $table->unsignedTinyInteger('day_of_week'); // 1 (Mon) to 7 (Sun)
                $table->time('start_time');
                $table->time('end_time');
                $table->string('availability_type', 20)->default('unavailable'); // unavailable | preferred
                $table->string('reason', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['teacher_profile_id', 'day_of_week', 'is_active'], 'idx_s9_ta_teacher_day');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('teacher_availabilities');

        if (Schema::hasTable('timetable_entries')) {
            try {
                Schema::table('timetable_entries', function (Blueprint $table) {
                    $table->dropIndex('idx_s9_tt_room_day_time');
                    $table->dropIndex('idx_s9_tt_status_day');
                });
            } catch (Throwable) {
            }

            Schema::table('timetable_entries', function (Blueprint $table) {
                foreach (['published_by', 'created_by', 'updated_by'] as $fk) {
                    if (Schema::hasColumn('timetable_entries', $fk)) {
                        try {
                            $table->dropForeign([$fk]);
                        } catch (Throwable) {
                        }
                    }
                }
                $cols = array_values(array_filter(
                    ['status', 'published_at', 'published_by', 'notes', 'created_by', 'updated_by'],
                    fn (string $c) => Schema::hasColumn('timetable_entries', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('rooms')) {
            Schema::table('rooms', function (Blueprint $table) {
                foreach (['created_by', 'updated_by'] as $fk) {
                    if (Schema::hasColumn('rooms', $fk)) {
                        try {
                            $table->dropForeign([$fk]);
                        } catch (Throwable) {
                        }
                    }
                }
                $cols = array_values(array_filter(
                    ['code', 'building', 'floor', 'description', 'created_by', 'updated_by'],
                    fn (string $c) => Schema::hasColumn('rooms', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
