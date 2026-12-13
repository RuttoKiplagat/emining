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
        if (! Schema::hasTable('student_unit_results')) {
            return;
        }

        Schema::table('student_unit_results', function (Blueprint $table) {
            if (! Schema::hasColumn('student_unit_results', 'processing_batch_ref')) {
                $table->string('processing_batch_ref', 40)->nullable()->after('calculation_metadata');
            }
            if (! Schema::hasColumn('student_unit_results', 'approval_status')) {
                $table->string('approval_status', 30)->default('draft')->after('result_status');
            }
            if (! Schema::hasColumn('student_unit_results', 'approval_notes')) {
                $table->string('approval_notes', 500)->nullable()->after('approved_at');
            }
            if (! Schema::hasColumn('student_unit_results', 'rejected_by')) {
                $table->foreignId('rejected_by')->nullable()->after('approval_notes')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('student_unit_results', 'rejected_at')) {
                $table->timestamp('rejected_at')->nullable()->after('rejected_by');
            }
            if (! Schema::hasColumn('student_unit_results', 'rejection_reason')) {
                $table->string('rejection_reason', 500)->nullable()->after('rejected_at');
            }
            if (! Schema::hasColumn('student_unit_results', 'published_by')) {
                $table->foreignId('published_by')->nullable()->after('is_published')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('student_unit_results', 'published_at')) {
                $table->timestamp('published_at')->nullable()->after('published_by');
            }
            if (! Schema::hasColumn('student_unit_results', 'withdrawn_by')) {
                $table->foreignId('withdrawn_by')->nullable()->after('published_at')->constrained('users')->nullOnDelete();
            }
            if (! Schema::hasColumn('student_unit_results', 'withdrawn_at')) {
                $table->timestamp('withdrawn_at')->nullable()->after('withdrawn_by');
            }
            if (! Schema::hasColumn('student_unit_results', 'withdrawal_reason')) {
                $table->string('withdrawal_reason', 500)->nullable()->after('withdrawn_at');
            }
        });

        // Safe additive indexes
        Schema::table('student_unit_results', function (Blueprint $table) {
            $table->index(['semester_id', 'approval_status', 'is_published'], 'idx_s84_results_approval_pub');
            $table->index(['processing_batch_ref'], 'idx_s84_results_batch_ref');
        });

        // Backfill legacy already-published or already-approved records cleanly without altering academic outcome
        DB::table('student_unit_results')
            ->where(function ($query) {
                $query->where('is_published', true)
                    ->orWhereIn('result_status', ['approved', 'published', 'frozen'])
                    ->orWhereNotNull('approved_at');
            })
            ->where('approval_status', 'draft')
            ->update(['approval_status' => 'approved']);
    }

    public function down(): void
    {
        if (! Schema::hasTable('student_unit_results')) {
            return;
        }

        Schema::table('student_unit_results', function (Blueprint $table) {
            foreach (['idx_s84_results_approval_pub', 'idx_s84_results_batch_ref'] as $idx) {
                try {
                    $table->dropIndex($idx);
                } catch (Throwable) {
                    // Index may already be absent
                }
            }

            foreach (['rejected_by', 'published_by', 'withdrawn_by'] as $fkColumn) {
                if (Schema::hasColumn('student_unit_results', $fkColumn)) {
                    try {
                        $table->dropConstrainedForeignId($fkColumn);
                    } catch (Throwable) {
                        $table->dropColumn($fkColumn);
                    }
                }
            }

            $dropCols = array_values(array_filter([
                'processing_batch_ref',
                'approval_status',
                'approval_notes',
                'rejected_at',
                'rejection_reason',
                'published_at',
                'withdrawn_at',
                'withdrawal_reason',
            ], fn (string $col) => Schema::hasColumn('student_unit_results', $col)));

            if ($dropCols !== []) {
                $table->dropColumn($dropCols);
            }
        });
    }
};
