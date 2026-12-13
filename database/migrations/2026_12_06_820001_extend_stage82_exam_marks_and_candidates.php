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
        if (! Schema::hasTable('exam_marks')) {
            return;
        }

        Schema::table('exam_marks', function (Blueprint $table) {
            if (! Schema::hasColumn('exam_marks', 'max_score')) {
                $table->decimal('max_score', 8, 2)->nullable()->after('score');
            }
            if (! Schema::hasColumn('exam_marks', 'entry_status')) {
                $table->string('entry_status', 30)->default('draft')->after('irregularity_reported');
            }
            if (! Schema::hasColumn('exam_marks', 'entered_by')) {
                $table->foreignId('entered_by')->nullable()->after('remarks')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('exam_marks', 'updated_by')) {
                $table->foreignId('updated_by')->nullable()->after('entered_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('exam_marks', 'submitted_by')) {
                $table->foreignId('submitted_by')->nullable()->after('updated_by')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('exam_marks', 'submitted_at')) {
                $table->timestamp('submitted_at')->nullable()->after('submitted_by');
            }
            if (! Schema::hasColumn('exam_marks', 'locked_by')) {
                $table->foreignId('locked_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('exam_marks', 'locked_at')) {
                $table->timestamp('locked_at')->nullable()->after('locked_by');
            }
            if (! Schema::hasColumn('exam_marks', 'override_reason')) {
                $table->string('override_reason', 500)->nullable()->after('locked_at');
            }
        });

        try {
            Schema::table('exam_marks', function (Blueprint $table) {
                $table->index(['exam_paper_id', 'entry_status'], 'idx_s82_marks_paper_status');
            });
        } catch (Throwable) {
            // Index already exists on re-run
        }

        // Backfill max_score and entry_status non-destructively from existing exam papers
        $papers = DB::table('exam_papers')->select(['id', 'max_score', 'status'])->get();
        foreach ($papers as $paper) {
            $targetEntryStatus = match ((string) $paper->status) {
                'locked' => 'locked',
                'submitted' => 'submitted',
                default => 'draft',
            };

            DB::table('exam_marks')
                ->where('exam_paper_id', $paper->id)
                ->whereNull('max_score')
                ->update(['max_score' => $paper->max_score]);

            if ($targetEntryStatus !== 'draft') {
                DB::table('exam_marks')
                    ->where('exam_paper_id', $paper->id)
                    ->where('entry_status', 'draft')
                    ->update(['entry_status' => $targetEntryStatus]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('exam_marks')) {
            return;
        }

        try {
            Schema::table('exam_marks', function (Blueprint $table) {
                $table->dropIndex('idx_s82_marks_paper_status');
            });
        } catch (Throwable) {
            // Safe skip if absent
        }

        Schema::table('exam_marks', function (Blueprint $table) {
            foreach (['locked_by', 'submitted_by', 'updated_by', 'entered_by'] as $fkCol) {
                if (Schema::hasColumn('exam_marks', $fkCol)) {
                    $table->dropConstrainedForeignId($fkCol);
                }
            }
            foreach (['override_reason', 'locked_at', 'submitted_at', 'entry_status', 'max_score'] as $col) {
                if (Schema::hasColumn('exam_marks', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
