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
        if (Schema::hasTable('admission_applications')) {
            if (DB::getDriverName() === 'sqlite') {
                Schema::table('admission_applications', function (Blueprint $table) {
                    $table->string('status', 40)->default('pending')->change();
                });
            } else {
                DB::statement("ALTER TABLE `admission_applications` MODIFY `status` VARCHAR(40) NOT NULL DEFAULT 'pending'");
            }

            Schema::table('admission_applications', function (Blueprint $table) {
                if (! Schema::hasColumn('admission_applications', 'reference_number')) {
                    $table->string('reference_number', 40)->nullable()->after('id');
                }
                if (! Schema::hasColumn('admission_applications', 'alternative_phone')) {
                    $table->string('alternative_phone', 50)->nullable()->after('phone');
                }
                if (! Schema::hasColumn('admission_applications', 'academic_year_id')) {
                    $table->foreignId('academic_year_id')->nullable()->after('intake_id')->constrained('academic_years')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'semester_id')) {
                    $table->foreignId('semester_id')->nullable()->after('academic_year_id')->constrained('semesters')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'class_group_id')) {
                    $table->foreignId('class_group_id')->nullable()->after('semester_id')->constrained('classes')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'previous_institution')) {
                    $table->string('previous_institution', 200)->nullable()->after('address');
                }
                if (! Schema::hasColumn('admission_applications', 'highest_qualification')) {
                    $table->string('highest_qualification', 150)->nullable()->after('previous_institution');
                }
                if (! Schema::hasColumn('admission_applications', 'qualification_year')) {
                    $table->unsignedSmallInteger('qualification_year')->nullable()->after('highest_qualification');
                }
                if (! Schema::hasColumn('admission_applications', 'qualification_grade')) {
                    $table->string('qualification_grade', 50)->nullable()->after('qualification_year');
                }
                if (! Schema::hasColumn('admission_applications', 'guardian_name')) {
                    $table->string('guardian_name', 150)->nullable()->after('qualification_grade');
                }
                if (! Schema::hasColumn('admission_applications', 'guardian_relationship')) {
                    $table->string('guardian_relationship', 50)->nullable()->after('guardian_name');
                }
                if (! Schema::hasColumn('admission_applications', 'guardian_phone')) {
                    $table->string('guardian_phone', 50)->nullable()->after('guardian_relationship');
                }
                if (! Schema::hasColumn('admission_applications', 'guardian_email')) {
                    $table->string('guardian_email', 150)->nullable()->after('guardian_phone');
                }
                if (! Schema::hasColumn('admission_applications', 'submitted_at')) {
                    $table->timestamp('submitted_at')->nullable()->after('application_date');
                }
                if (! Schema::hasColumn('admission_applications', 'submitted_by')) {
                    $table->foreignId('submitted_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'decided_by')) {
                    $table->foreignId('decided_by')->nullable()->after('review_date')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'decided_at')) {
                    $table->timestamp('decided_at')->nullable()->after('decided_by');
                }
                if (! Schema::hasColumn('admission_applications', 'accepted_by')) {
                    $table->foreignId('accepted_by')->nullable()->after('decided_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'accepted_at')) {
                    $table->timestamp('accepted_at')->nullable()->after('accepted_by');
                }
                if (! Schema::hasColumn('admission_applications', 'enrolled_by')) {
                    $table->foreignId('enrolled_by')->nullable()->after('accepted_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('admission_applications', 'enrolled_at')) {
                    $table->timestamp('enrolled_at')->nullable()->after('enrolled_by');
                }
                if (! Schema::hasColumn('admission_applications', 'review_notes')) {
                    $table->text('review_notes')->nullable()->after('remarks');
                }
                if (! Schema::hasColumn('admission_applications', 'rejection_reason')) {
                    $table->text('rejection_reason')->nullable()->after('review_notes');
                }
                if (! Schema::hasColumn('admission_applications', 'missing_documents_notes')) {
                    $table->text('missing_documents_notes')->nullable()->after('rejection_reason');
                }
                if (! Schema::hasColumn('admission_applications', 'conversion_notes')) {
                    $table->text('conversion_notes')->nullable()->after('missing_documents_notes');
                }
                if (! Schema::hasColumn('admission_applications', 'created_enrollment_id')) {
                    $table->foreignId('created_enrollment_id')->nullable()->after('created_student_id')->constrained('student_enrollments')->nullOnDelete();
                }

                if (! Schema::hasIndex('admission_applications', 'uq_s7_apps_reference_number')) {
                    $table->unique('reference_number', 'uq_s7_apps_reference_number');
                }
                if (! Schema::hasIndex('admission_applications', 'idx_s7_apps_status_intake')) {
                    $table->index(['status', 'intake_id'], 'idx_s7_apps_status_intake');
                }
                if (! Schema::hasIndex('admission_applications', 'idx_s7_apps_program_status')) {
                    $table->index(['program_id', 'status'], 'idx_s7_apps_program_status');
                }
                if (! Schema::hasIndex('admission_applications', 'idx_s7_apps_email')) {
                    $table->index('email', 'idx_s7_apps_email');
                }
                if (! Schema::hasIndex('admission_applications', 'idx_s7_apps_nid')) {
                    $table->index('national_id', 'idx_s7_apps_nid');
                }
            });

            // Non-destructive backfill of reference_number on existing historical rows
            DB::table('admission_applications')
                ->whereNull('reference_number')
                ->orderBy('id')
                ->chunkById(200, function ($rows) {
                    foreach ($rows as $row) {
                        $year = $row->created_at ? substr((string) $row->created_at, 0, 4) : date('Y');
                        if (! ctype_digit($year)) {
                            $year = date('Y');
                        }
                        DB::table('admission_applications')
                            ->where('id', $row->id)
                            ->update([
                                'reference_number' => sprintf('APP-%s-%06d', $year, $row->id),
                            ]);
                    }
                });
        }

        if (! Schema::hasTable('admission_application_status_histories')) {
            Schema::create('admission_application_status_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('admission_application_id')
                    ->constrained('admission_applications', 'id', 'fk_s7_app_hist_app')
                    ->cascadeOnDelete();
                $table->string('from_status', 40)->nullable();
                $table->string('to_status', 40);
                $table->string('action', 60)->default('status_changed');
                $table->text('reason')->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('changed_by')
                    ->nullable()
                    ->constrained('users', 'id', 'fk_s7_app_hist_user')
                    ->nullOnDelete();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['admission_application_id', 'created_at'], 'idx_s7_app_hist_app_created');
            });
        }

        if (Schema::hasTable('documents')) {
            $this->makeDocumentUserIdNullable();

            Schema::table('documents', function (Blueprint $table) {
                if (! Schema::hasColumn('documents', 'admission_application_id')) {
                    $table->foreignId('admission_application_id')
                        ->nullable()
                        ->after('user_id')
                        ->constrained('admission_applications')
                        ->cascadeOnDelete();
                }
                if (! Schema::hasColumn('documents', 'verification_status')) {
                    $table->string('verification_status', 30)->default('pending')->after('is_verified');
                }
                if (! Schema::hasColumn('documents', 'verified_by')) {
                    $table->foreignId('verified_by')->nullable()->after('verification_status')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('documents', 'verified_at')) {
                    $table->timestamp('verified_at')->nullable()->after('verified_by');
                }
                if (! Schema::hasColumn('documents', 'rejected_by')) {
                    $table->foreignId('rejected_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('documents', 'rejected_at')) {
                    $table->timestamp('rejected_at')->nullable()->after('rejected_by');
                }
                if (! Schema::hasColumn('documents', 'rejection_reason')) {
                    $table->text('rejection_reason')->nullable()->after('rejected_at');
                }
                if (! Schema::hasColumn('documents', 'replaced_by_document_id')) {
                    $table->foreignId('replaced_by_document_id')->nullable()->after('rejection_reason')->constrained('documents')->nullOnDelete();
                }
                if (! Schema::hasColumn('documents', 'version')) {
                    $table->unsignedInteger('version')->default(1)->after('replaced_by_document_id');
                }
                if (! Schema::hasColumn('documents', 'notes')) {
                    $table->text('notes')->nullable()->after('version');
                }

                if (! Schema::hasIndex('documents', 'idx_s7_docs_app_type')) {
                    $table->index(['admission_application_id', 'document_type'], 'idx_s7_docs_app_type');
                }
                if (! Schema::hasIndex('documents', 'idx_s7_docs_verif_status')) {
                    $table->index(['verification_status', 'is_verified'], 'idx_s7_docs_verif_status');
                }
            });

            DB::table('documents')
                ->where('is_verified', true)
                ->update(['verification_status' => 'verified']);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('documents')) {
            Schema::table('documents', function (Blueprint $table) {
                foreach (['idx_s7_docs_verif_status', 'idx_s7_docs_app_type'] as $idx) {
                    if (Schema::hasIndex('documents', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
                foreach (['replaced_by_document_id', 'rejected_by', 'verified_by', 'admission_application_id'] as $fkCol) {
                    if (Schema::hasColumn('documents', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                foreach (['notes', 'version', 'rejection_reason', 'rejected_at', 'verified_at', 'verification_status'] as $col) {
                    if (Schema::hasColumn('documents', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('admission_application_status_histories');

        if (Schema::hasTable('admission_applications')) {
            Schema::table('admission_applications', function (Blueprint $table) {
                foreach ([
                    'uq_s7_apps_reference_number',
                    'idx_s7_apps_status_intake',
                    'idx_s7_apps_program_status',
                    'idx_s7_apps_email',
                    'idx_s7_apps_nid',
                ] as $idx) {
                    if (Schema::hasIndex('admission_applications', $idx)) {
                        $table->dropIndex($idx);
                    }
                }

                foreach ([
                    'created_enrollment_id',
                    'enrolled_by',
                    'accepted_by',
                    'decided_by',
                    'submitted_by',
                    'class_group_id',
                    'semester_id',
                    'academic_year_id',
                ] as $fkCol) {
                    if (Schema::hasColumn('admission_applications', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }

                $dropCols = array_values(array_filter([
                    'reference_number',
                    'alternative_phone',
                    'previous_institution',
                    'highest_qualification',
                    'qualification_year',
                    'qualification_grade',
                    'guardian_name',
                    'guardian_relationship',
                    'guardian_phone',
                    'guardian_email',
                    'submitted_at',
                    'decided_at',
                    'accepted_at',
                    'enrolled_at',
                    'review_notes',
                    'rejection_reason',
                    'missing_documents_notes',
                    'conversion_notes',
                ], fn (string $c) => Schema::hasColumn('admission_applications', $c)));

                if ($dropCols !== []) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }

    private function makeDocumentUserIdNullable(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('documents', function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->change();
            });

            return;
        }

        $dbName = DB::getDatabaseName();
        $fkRows = DB::select(
            'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL',
            [$dbName, 'documents', 'user_id']
        );

        foreach ($fkRows as $row) {
            Schema::table('documents', function (Blueprint $table) use ($row) {
                $table->dropForeign($row->CONSTRAINT_NAME);
            });
        }

        DB::statement('ALTER TABLE `documents` MODIFY `user_id` BIGINT UNSIGNED NULL');

        Schema::table('documents', function (Blueprint $table) {
            $table->foreign('user_id', 'documents_user_id_foreign')
                ->references('id')
                ->on('users')
                ->onDelete('cascade');
        });
    }
};
