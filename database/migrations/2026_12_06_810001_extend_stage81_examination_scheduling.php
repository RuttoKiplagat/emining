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
        if (Schema::hasTable('exam_periods')) {
            Schema::table('exam_periods', function (Blueprint $table) {
                if (! Schema::hasColumn('exam_periods', 'code')) {
                    $table->string('code', 40)->nullable()->after('id');
                }
                if (! Schema::hasColumn('exam_periods', 'description')) {
                    $table->text('description')->nullable()->after('name');
                }
                if (! Schema::hasColumn('exam_periods', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_periods', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });

            $existingPeriods = DB::table('exam_periods')->whereNull('code')->orderBy('id')->get(['id', 'start_date', 'created_at']);
            foreach ($existingPeriods as $period) {
                $year = $period->start_date
                    ? substr((string) $period->start_date, 0, 4)
                    : ($period->created_at ? substr((string) $period->created_at, 0, 4) : date('Y'));
                $code = sprintf('EXMP-%s-%04d', $year, (int) $period->id);
                DB::table('exam_periods')->where('id', $period->id)->update(['code' => $code]);
            }

            Schema::table('exam_periods', function (Blueprint $table) {
                if (! Schema::hasIndex('exam_periods', 'uq_s81_exam_periods_code')) {
                    $table->unique('code', 'uq_s81_exam_periods_code');
                }
                if (! Schema::hasIndex('exam_periods', 'idx_s81_exam_periods_ay_sem_status')) {
                    $table->index(['academic_year_id', 'semester_id', 'status'], 'idx_s81_exam_periods_ay_sem_status');
                }
            });
        }

        if (Schema::hasTable('exam_papers')) {
            // Ensure dedicated single-column indexes exist for MySQL/MariaDB FKs BEFORE dropping the legacy unique index
            Schema::table('exam_papers', function (Blueprint $table) {
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_period')) {
                    $table->index('exam_period_id', 'idx_s81_ep_period');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_unit')) {
                    $table->index('unit_id', 'idx_s81_ep_unit');
                }
            });

            Schema::table('exam_papers', function (Blueprint $table) {
                if (Schema::hasIndex('exam_papers', 'exam_papers_exam_period_id_unit_id_unique')) {
                    $table->dropUnique('exam_papers_exam_period_id_unit_id_unique');
                }

                if (! Schema::hasColumn('exam_papers', 'reference_number')) {
                    $table->string('reference_number', 40)->nullable()->after('id');
                }
                if (! Schema::hasColumn('exam_papers', 'title')) {
                    $table->string('title', 200)->nullable()->after('reference_number');
                }
                if (! Schema::hasColumn('exam_papers', 'exam_type')) {
                    $table->string('exam_type', 40)->default('end_of_semester')->after('unit_id');
                }
                if (! Schema::hasColumn('exam_papers', 'program_id')) {
                    $table->foreignId('program_id')->nullable()->after('unit_id')->constrained('programs')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'academic_level')) {
                    $table->unsignedSmallInteger('academic_level')->nullable()->after('program_id');
                }
                if (! Schema::hasColumn('exam_papers', 'class_group_id')) {
                    $table->foreignId('class_group_id')->nullable()->after('academic_level')->constrained('classes')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'start_time')) {
                    $table->time('start_time')->nullable()->after('exam_date');
                }
                if (! Schema::hasColumn('exam_papers', 'end_time')) {
                    $table->time('end_time')->nullable()->after('start_time');
                }
                if (! Schema::hasColumn('exam_papers', 'room_id')) {
                    $table->foreignId('room_id')->nullable()->after('duration_minutes')->constrained('rooms')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'venue')) {
                    $table->string('venue', 150)->nullable()->after('room_id');
                }
                if (! Schema::hasColumn('exam_papers', 'invigilator_id')) {
                    $table->foreignId('invigilator_id')->nullable()->after('venue')->constrained('teacher_profiles')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'instructions')) {
                    $table->text('instructions')->nullable()->after('weight');
                }
                if (! Schema::hasColumn('exam_papers', 'cancellation_reason')) {
                    $table->text('cancellation_reason')->nullable()->after('status');
                }
                if (! Schema::hasColumn('exam_papers', 'scheduled_by')) {
                    $table->foreignId('scheduled_by')->nullable()->after('cancellation_reason')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'scheduled_at')) {
                    $table->timestamp('scheduled_at')->nullable()->after('scheduled_by');
                }
                if (! Schema::hasColumn('exam_papers', 'approved_by')) {
                    $table->foreignId('approved_by')->nullable()->after('scheduled_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'approved_at')) {
                    $table->timestamp('approved_at')->nullable()->after('approved_by');
                }
                if (! Schema::hasColumn('exam_papers', 'started_at')) {
                    $table->timestamp('started_at')->nullable()->after('approved_at');
                }
                if (! Schema::hasColumn('exam_papers', 'completed_at')) {
                    $table->timestamp('completed_at')->nullable()->after('started_at');
                }
                if (! Schema::hasColumn('exam_papers', 'cancelled_by')) {
                    $table->foreignId('cancelled_by')->nullable()->after('completed_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'cancelled_at')) {
                    $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
                }
                if (! Schema::hasColumn('exam_papers', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('exam_papers', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });

            $existingPapers = DB::table('exam_papers')
                ->leftJoin('units', 'units.id', '=', 'exam_papers.unit_id')
                ->select('exam_papers.id', 'exam_papers.reference_number', 'exam_papers.title', 'exam_papers.exam_date', 'exam_papers.created_at', 'units.code as unit_code', 'units.name as unit_name')
                ->orderBy('exam_papers.id')
                ->get();

            foreach ($existingPapers as $paper) {
                $updates = [];
                if (empty($paper->reference_number)) {
                    $year = $paper->exam_date
                        ? substr((string) $paper->exam_date, 0, 4)
                        : ($paper->created_at ? substr((string) $paper->created_at, 0, 4) : date('Y'));
                    $updates['reference_number'] = sprintf('EXM-%s-%06d', $year, (int) $paper->id);
                }
                if (empty($paper->title)) {
                    $unitLabel = trim(($paper->unit_code ? $paper->unit_code.' - ' : '').($paper->unit_name ?? 'Examination'));
                    $updates['title'] = $unitLabel !== '' ? $unitLabel : 'Unit Examination';
                }
                if ($updates !== []) {
                    DB::table('exam_papers')->where('id', $paper->id)->update($updates);
                }
            }

            Schema::table('exam_papers', function (Blueprint $table) {
                if (! Schema::hasIndex('exam_papers', 'uq_s81_exampapers_ref')) {
                    $table->unique('reference_number', 'uq_s81_exampapers_ref');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_period_status')) {
                    $table->index(['exam_period_id', 'status'], 'idx_s81_ep_period_status');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_date_room')) {
                    $table->index(['exam_date', 'room_id', 'status'], 'idx_s81_ep_date_room');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_class_date')) {
                    $table->index(['class_group_id', 'exam_date', 'status'], 'idx_s81_ep_class_date');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_unit_type')) {
                    $table->index(['unit_id', 'exam_type', 'status'], 'idx_s81_ep_unit_type');
                }
                if (! Schema::hasIndex('exam_papers', 'idx_s81_ep_invig_date')) {
                    $table->index(['invigilator_id', 'exam_date', 'status'], 'idx_s81_ep_invig_date');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('exam_papers')) {
            Schema::table('exam_papers', function (Blueprint $table) {
                foreach ([
                    'uq_s81_exampapers_ref',
                    'idx_s81_ep_period_status',
                    'idx_s81_ep_date_room',
                    'idx_s81_ep_class_date',
                    'idx_s81_ep_unit_type',
                    'idx_s81_ep_invig_date',
                ] as $idx) {
                    if (Schema::hasIndex('exam_papers', $idx)) {
                        $table->dropIndex($idx);
                    }
                }

                foreach ([
                    'updated_by',
                    'created_by',
                    'cancelled_by',
                    'approved_by',
                    'scheduled_by',
                    'invigilator_id',
                    'room_id',
                    'class_group_id',
                    'program_id',
                ] as $fkCol) {
                    if (Schema::hasColumn('exam_papers', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }

                $dropCols = array_values(array_filter([
                    'reference_number',
                    'title',
                    'exam_type',
                    'academic_level',
                    'start_time',
                    'end_time',
                    'venue',
                    'instructions',
                    'cancellation_reason',
                    'scheduled_at',
                    'approved_at',
                    'started_at',
                    'completed_at',
                    'cancelled_at',
                ], fn (string $c) => Schema::hasColumn('exam_papers', $c)));

                if ($dropCols !== []) {
                    $table->dropColumn($dropCols);
                }
            });
        }

        if (Schema::hasTable('exam_periods')) {
            Schema::table('exam_periods', function (Blueprint $table) {
                foreach (['uq_s81_exam_periods_code', 'idx_s81_exam_periods_ay_sem_status'] as $idx) {
                    if (Schema::hasIndex('exam_periods', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
                foreach (['updated_by', 'created_by'] as $fkCol) {
                    if (Schema::hasColumn('exam_periods', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                $dropCols = array_values(array_filter(['code', 'description'], fn (string $c) => Schema::hasColumn('exam_periods', $c)));
                if ($dropCols !== []) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }
};
