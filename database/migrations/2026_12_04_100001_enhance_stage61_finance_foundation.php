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
        // 1. Additive schema enhancements on fee_structures
        if (Schema::hasTable('fee_structures')) {
            Schema::table('fee_structures', function (Blueprint $table) {
                if (! Schema::hasColumn('fee_structures', 'code')) {
                    $table->string('code', 50)->nullable()->after('id');
                }
                if (! Schema::hasColumn('fee_structures', 'semester_id')) {
                    $table->foreignId('semester_id')->nullable()->after('academic_year_id')->constrained('semesters')->nullOnDelete();
                }
                if (! Schema::hasColumn('fee_structures', 'intake_id')) {
                    $table->foreignId('intake_id')->nullable()->after('semester_id')->constrained('intakes')->nullOnDelete();
                }
                if (! Schema::hasColumn('fee_structures', 'currency')) {
                    $table->string('currency', 10)->default('KES')->after('amount');
                }
                if (! Schema::hasColumn('fee_structures', 'is_mandatory')) {
                    $table->boolean('is_mandatory')->default(true)->after('type');
                }
                if (! Schema::hasColumn('fee_structures', 'description')) {
                    $table->text('description')->nullable()->after('is_mandatory');
                }
                if (! Schema::hasColumn('fee_structures', 'effective_from')) {
                    $table->date('effective_from')->nullable()->after('is_active');
                }
                if (! Schema::hasColumn('fee_structures', 'effective_to')) {
                    $table->date('effective_to')->nullable()->after('effective_from');
                }
                if (! Schema::hasColumn('fee_structures', 'criteria_hash')) {
                    $table->string('criteria_hash', 64)->nullable()->after('effective_to');
                }
                if (! Schema::hasColumn('fee_structures', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('criteria_hash')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('fee_structures', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('fee_structures', 'deleted_at')) {
                    $table->softDeletes();
                }
            });

            Schema::table('fee_structures', function (Blueprint $table) {
                if (! Schema::hasIndex('fee_structures', 'uq_s61_fee_structures_code')) {
                    $table->unique('code', 'uq_s61_fee_structures_code');
                }
                if (! Schema::hasIndex('fee_structures', 'uq_s61_fee_structures_criteria_hash')) {
                    $table->unique('criteria_hash', 'uq_s61_fee_structures_criteria_hash');
                }
                if (! Schema::hasIndex('fee_structures', 'idx_s61_fee_structures_lookup')) {
                    $table->index(['program_id', 'academic_year_id', 'semester_id', 'type', 'is_active'], 'idx_s61_fee_structures_lookup');
                }
            });
        }

        // 2. Additive schema enhancements on student_accounts
        if (Schema::hasTable('student_accounts')) {
            Schema::table('student_accounts', function (Blueprint $table) {
                if (! Schema::hasColumn('student_accounts', 'account_number')) {
                    $table->string('account_number', 50)->nullable()->after('student_profile_id');
                }
                if (! Schema::hasColumn('student_accounts', 'currency')) {
                    $table->string('currency', 10)->default('KES')->after('account_number');
                }
                if (! Schema::hasColumn('student_accounts', 'credit_balance')) {
                    $table->decimal('credit_balance', 12, 2)->default(0)->after('balance');
                }
                if (! Schema::hasColumn('student_accounts', 'status')) {
                    $table->string('status', 20)->default('active')->after('credit_balance');
                }
                if (! Schema::hasColumn('student_accounts', 'remarks')) {
                    $table->text('remarks')->nullable()->after('status');
                }
                if (! Schema::hasColumn('student_accounts', 'last_billed_at')) {
                    $table->timestamp('last_billed_at')->nullable()->after('remarks');
                }
                if (! Schema::hasColumn('student_accounts', 'last_paid_at')) {
                    $table->timestamp('last_paid_at')->nullable()->after('last_billed_at');
                }
                if (! Schema::hasColumn('student_accounts', 'last_recalculated_at')) {
                    $table->timestamp('last_recalculated_at')->nullable()->after('last_paid_at');
                }
                if (! Schema::hasColumn('student_accounts', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('last_recalculated_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('student_accounts', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('student_accounts', 'deleted_at')) {
                    $table->softDeletes();
                }
            });

            Schema::table('student_accounts', function (Blueprint $table) {
                if (! Schema::hasIndex('student_accounts', 'uq_s61_student_accounts_number')) {
                    $table->unique('account_number', 'uq_s61_student_accounts_number');
                }
                if (! Schema::hasIndex('student_accounts', 'idx_s61_student_accounts_status_balance')) {
                    $table->index(['status', 'balance'], 'idx_s61_student_accounts_status_balance');
                }
            });
        }

        // 3. Upgrade legacy financial ON DELETE CASCADE FKs to ON DELETE RESTRICT on MariaDB/MySQL
        if (DB::getDriverName() !== 'sqlite') {
            $this->restrictForeignKey('fee_structures', 'program_id', 'programs');
            $this->restrictForeignKey('fee_structures', 'academic_year_id', 'academic_years');
            $this->restrictForeignKey('student_accounts', 'student_profile_id', 'student_profiles');
            $this->restrictForeignKey('invoices', 'student_profile_id', 'student_profiles');
            $this->restrictForeignKey('invoices', 'academic_year_id', 'academic_years');
            $this->restrictForeignKey('invoices', 'semester_id', 'semesters');
            $this->restrictForeignKey('payments', 'student_profile_id', 'student_profiles');
        }

        // 4. Safe non-destructive backfill for existing historical fee structures & student accounts
        $defaultCurrency = Schema::hasTable('settings')
            ? (DB::table('settings')->where('key', 'currency')->value('value') ?: 'KES')
            : 'KES';

        if (Schema::hasTable('fee_structures')) {
            $feeRows = DB::table('fee_structures')->select('id', 'code', 'currency')->get();
            foreach ($feeRows as $row) {
                $updates = [];
                if (empty($row->code)) {
                    $updates['code'] = sprintf('FEE-%04d', (int) $row->id);
                }
                if (empty($row->currency)) {
                    $updates['currency'] = $defaultCurrency;
                }
                if (! empty($updates)) {
                    DB::table('fee_structures')->where('id', $row->id)->update($updates);
                }
            }
        }

        if (Schema::hasTable('student_profiles') && Schema::hasTable('student_accounts')) {
            $now = now();
            $existingAccounts = DB::table('student_accounts')->select('id', 'student_profile_id', 'account_number', 'currency', 'total_billed', 'total_paid')->get();
            foreach ($existingAccounts as $acc) {
                $updates = [];
                if (empty($acc->account_number)) {
                    $updates['account_number'] = sprintf('FIN-STU-%05d', (int) $acc->student_profile_id);
                }
                if (empty($acc->currency)) {
                    $updates['currency'] = $defaultCurrency;
                }
                $billed = (float) $acc->total_billed;
                $paid = (float) $acc->total_paid;
                if ($paid > $billed) {
                    $updates['balance'] = 0;
                    $updates['credit_balance'] = round($paid - $billed, 2);
                }
                if (! empty($updates)) {
                    DB::table('student_accounts')->where('id', $acc->id)->update($updates);
                }
            }

            $missingStudents = DB::table('student_profiles')
                ->whereNull('deleted_at')
                ->whereNotIn('id', DB::table('student_accounts')->pluck('student_profile_id')->all())
                ->pluck('id');

            foreach ($missingStudents as $studentId) {
                $totalBilled = (float) DB::table('invoices')
                    ->where('student_profile_id', $studentId)
                    ->whereNull('deleted_at')
                    ->where('status', '!=', 'cancelled')
                    ->sum('amount');

                $totalPaid = (float) DB::table('payments')
                    ->where('student_profile_id', $studentId)
                    ->whereNull('deleted_at')
                    ->where('status', 'completed')
                    ->sum('amount');

                $balance = round(max(0.0, $totalBilled - $totalPaid), 2);
                $credit = round(max(0.0, $totalPaid - $totalBilled), 2);

                DB::table('student_accounts')->insert([
                    'student_profile_id' => $studentId,
                    'account_number' => sprintf('FIN-STU-%05d', (int) $studentId),
                    'currency' => $defaultCurrency,
                    'total_billed' => round($totalBilled, 2),
                    'total_paid' => round($totalPaid, 2),
                    'balance' => $balance,
                    'credit_balance' => $credit,
                    'status' => 'active',
                    'last_recalculated_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            $this->restoreCascadeForeignKey('payments', 'student_profile_id', 'student_profiles');
            $this->restoreCascadeForeignKey('invoices', 'semester_id', 'semesters');
            $this->restoreCascadeForeignKey('invoices', 'academic_year_id', 'academic_years');
            $this->restoreCascadeForeignKey('invoices', 'student_profile_id', 'student_profiles');
            $this->restoreCascadeForeignKey('student_accounts', 'student_profile_id', 'student_profiles');
            $this->restoreCascadeForeignKey('fee_structures', 'academic_year_id', 'academic_years');
            $this->restoreCascadeForeignKey('fee_structures', 'program_id', 'programs');
        }

        if (Schema::hasTable('student_accounts')) {
            Schema::table('student_accounts', function (Blueprint $table) {
                if (Schema::hasIndex('student_accounts', 'uq_s61_student_accounts_number')) {
                    $table->dropUnique('uq_s61_student_accounts_number');
                }
                if (Schema::hasIndex('student_accounts', 'idx_s61_student_accounts_status_balance')) {
                    $table->dropIndex('idx_s61_student_accounts_status_balance');
                }
                foreach (['created_by', 'updated_by'] as $fkCol) {
                    if (Schema::hasColumn('student_accounts', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                $dropCols = array_values(array_filter([
                    'account_number', 'currency', 'credit_balance', 'status', 'remarks',
                    'last_billed_at', 'last_paid_at', 'last_recalculated_at', 'deleted_at',
                ], fn ($col) => Schema::hasColumn('student_accounts', $col)));
                if (! empty($dropCols)) {
                    $table->dropColumn($dropCols);
                }
            });
        }

        if (Schema::hasTable('fee_structures')) {
            Schema::table('fee_structures', function (Blueprint $table) {
                if (Schema::hasIndex('fee_structures', 'uq_s61_fee_structures_code')) {
                    $table->dropUnique('uq_s61_fee_structures_code');
                }
                if (Schema::hasIndex('fee_structures', 'uq_s61_fee_structures_criteria_hash')) {
                    $table->dropUnique('uq_s61_fee_structures_criteria_hash');
                }
                if (Schema::hasIndex('fee_structures', 'idx_s61_fee_structures_lookup')) {
                    $table->dropIndex('idx_s61_fee_structures_lookup');
                }
                foreach (['semester_id', 'intake_id', 'created_by', 'updated_by'] as $fkCol) {
                    if (Schema::hasColumn('fee_structures', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                $dropCols = array_values(array_filter([
                    'code', 'currency', 'is_mandatory', 'description',
                    'effective_from', 'effective_to', 'criteria_hash', 'deleted_at',
                ], fn ($col) => Schema::hasColumn('fee_structures', $col)));
                if (! empty($dropCols)) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }

    protected function restrictForeignKey(string $table, string $column, string $referencedTable): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $schema = DB::getDatabaseName();
        $row = DB::selectOne(
            'SELECT kcu.CONSTRAINT_NAME, rc.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = ? AND kcu.TABLE_NAME = ? AND kcu.COLUMN_NAME = ?
               AND kcu.REFERENCED_TABLE_NAME = ?
             LIMIT 1',
            [$schema, $table, $column, $referencedTable]
        );

        if (! $row || strtoupper((string) $row->DELETE_RULE) === 'RESTRICT') {
            return;
        }

        $constraint = $row->CONSTRAINT_NAME;
        Schema::table($table, function (Blueprint $blueprint) use ($column, $constraint, $referencedTable) {
            $blueprint->dropForeign($constraint);
            $blueprint->foreign($column, $constraint)
                ->references('id')
                ->on($referencedTable)
                ->restrictOnDelete();
        });
    }

    protected function restoreCascadeForeignKey(string $table, string $column, string $referencedTable): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        $schema = DB::getDatabaseName();
        $row = DB::selectOne(
            'SELECT kcu.CONSTRAINT_NAME, rc.DELETE_RULE
             FROM information_schema.KEY_COLUMN_USAGE kcu
             JOIN information_schema.REFERENTIAL_CONSTRAINTS rc
               ON rc.CONSTRAINT_SCHEMA = kcu.CONSTRAINT_SCHEMA
              AND rc.CONSTRAINT_NAME = kcu.CONSTRAINT_NAME
             WHERE kcu.TABLE_SCHEMA = ? AND kcu.TABLE_NAME = ? AND kcu.COLUMN_NAME = ?
               AND kcu.REFERENCED_TABLE_NAME = ?
             LIMIT 1',
            [$schema, $table, $column, $referencedTable]
        );

        if (! $row || strtoupper((string) $row->DELETE_RULE) === 'CASCADE') {
            return;
        }

        $constraint = $row->CONSTRAINT_NAME;
        Schema::table($table, function (Blueprint $blueprint) use ($column, $constraint, $referencedTable) {
            $blueprint->dropForeign($constraint);
            $blueprint->foreign($column, $constraint)
                ->references('id')
                ->on($referencedTable)
                ->cascadeOnDelete();
        });
    }
};
