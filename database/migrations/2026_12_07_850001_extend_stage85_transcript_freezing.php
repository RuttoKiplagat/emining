<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('student_semester_summaries')) {
            return;
        }

        Schema::table('student_semester_summaries', function (Blueprint $table) {
            if (! Schema::hasColumn('student_semester_summaries', 'frozen_by')) {
                $table->foreignId('frozen_by')->nullable()->after('is_frozen_transcript')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('student_semester_summaries', 'frozen_at')) {
                $table->timestamp('frozen_at')->nullable()->after('frozen_by');
            }
            if (! Schema::hasColumn('student_semester_summaries', 'freeze_notes')) {
                $table->string('freeze_notes', 500)->nullable()->after('frozen_at');
            }
            if (! Schema::hasColumn('student_semester_summaries', 'unfrozen_by')) {
                $table->foreignId('unfrozen_by')->nullable()->after('freeze_notes')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('student_semester_summaries', 'unfrozen_at')) {
                $table->timestamp('unfrozen_at')->nullable()->after('unfrozen_by');
            }
            if (! Schema::hasColumn('student_semester_summaries', 'unfreeze_reason')) {
                $table->string('unfreeze_reason', 500)->nullable()->after('unfrozen_at');
            }
        });

        Schema::table('student_semester_summaries', function (Blueprint $table) {
            $table->index(['semester_id', 'is_frozen_transcript'], 'idx_s85_sem_summaries_frozen');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('student_semester_summaries')) {
            return;
        }

        Schema::table('student_semester_summaries', function (Blueprint $table) {
            try {
                $table->dropIndex('idx_s85_sem_summaries_frozen');
            } catch (Throwable) {
                // Index may already be absent
            }

            foreach (['frozen_by', 'unfrozen_by'] as $fkCol) {
                if (Schema::hasColumn('student_semester_summaries', $fkCol)) {
                    try {
                        $table->dropConstrainedForeignId($fkCol);
                    } catch (Throwable) {
                        $table->dropColumn($fkCol);
                    }
                }
            }

            $dropCols = array_values(array_filter([
                'frozen_at',
                'freeze_notes',
                'unfrozen_at',
                'unfreeze_reason',
            ], fn (string $col) => Schema::hasColumn('student_semester_summaries', $col)));

            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
