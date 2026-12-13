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
        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasColumn('payments', 'provider')) {
                    $table->string('provider', 40)->nullable()->after('payment_method');
                }
                if (! Schema::hasColumn('payments', 'payer_phone')) {
                    $table->string('payer_phone', 30)->nullable()->after('external_reference');
                }
                if (! Schema::hasColumn('payments', 'payer_name')) {
                    $table->string('payer_name', 160)->nullable()->after('payer_phone');
                }
                if (! Schema::hasColumn('payments', 'verified_at')) {
                    $table->timestamp('verified_at')->nullable()->after('verification_status');
                }
                if (! Schema::hasColumn('payments', 'verified_by')) {
                    $table->foreignId('verified_by')->nullable()->after('verified_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('payments', 'reconciled_at')) {
                    $table->timestamp('reconciled_at')->nullable()->after('verified_by');
                }
                if (! Schema::hasColumn('payments', 'reconciled_by')) {
                    $table->foreignId('reconciled_by')->nullable()->after('reconciled_at')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('payments', 'provider_metadata')) {
                    $table->json('provider_metadata')->nullable()->after('remarks');
                }
            });
        }

        if (! Schema::hasTable('mpesa_transactions')) {
            Schema::create('mpesa_transactions', function (Blueprint $table) {
                $table->id();
                $table->string('transaction_mode', 20)->default('stk_push');
                $table->string('merchant_request_id', 100)->nullable();
                $table->string('checkout_request_id', 100)->nullable();
                $table->string('mpesa_receipt_number', 80)->nullable();
                $table->string('idempotency_key', 100)->nullable();
                $table->foreignId('student_profile_id')->nullable()->constrained('student_profiles')->restrictOnDelete();
                $table->foreignId('student_account_id')->nullable()->constrained('student_accounts')->restrictOnDelete();
                $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
                $table->foreignId('payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->string('phone_number', 30)->nullable();
                $table->string('payer_name', 160)->nullable();
                $table->string('account_reference', 100)->nullable();
                $table->decimal('amount', 12, 2);
                $table->decimal('expected_amount', 12, 2)->nullable();
                $table->string('currency', 10)->default('KES');
                $table->string('environment', 20)->default('sandbox');
                $table->string('verification_mode', 40)->nullable();
                $table->string('status', 30)->default('initiated');
                $table->string('reconciliation_status', 30)->default('pending');
                $table->string('result_code', 30)->nullable();
                $table->string('result_desc', 255)->nullable();
                $table->timestamp('transaction_time')->nullable();
                $table->timestamp('callback_received_at')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reconciled_at')->nullable();
                $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('initiated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->text('resolution_notes')->nullable();
                $table->json('raw_request')->nullable();
                $table->json('raw_callback')->nullable();
                $table->json('raw_query')->nullable();
                $table->timestamps();

                $table->unique('checkout_request_id', 'uq_s65_mpesa_checkout_id');
                $table->unique('mpesa_receipt_number', 'uq_s65_mpesa_receipt');
                $table->unique('idempotency_key', 'uq_s65_mpesa_idem');
                $table->index(['student_profile_id', 'status'], 'idx_s65_mpesa_stu_status');
                $table->index('reconciliation_status', 'idx_s65_mpesa_recon_status');
                $table->index('account_reference', 'idx_s65_mpesa_account_ref');
            });
        }

        if (! Schema::hasTable('bank_statement_imports')) {
            Schema::create('bank_statement_imports', function (Blueprint $table) {
                $table->id();
                $table->string('bank_name', 100);
                $table->string('account_number', 60)->nullable();
                $table->string('file_name', 255);
                $table->string('file_path', 255)->nullable();
                $table->char('file_hash', 64);
                $table->string('currency', 10)->default('KES');
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('matched_rows')->default(0);
                $table->unsignedInteger('unmatched_rows')->default(0);
                $table->unsignedInteger('duplicate_rows')->default(0);
                $table->unsignedInteger('reconciled_rows')->default(0);
                $table->unsignedInteger('failed_rows')->default(0);
                $table->string('status', 30)->default('processed');
                $table->foreignId('imported_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('imported_at');
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique('file_hash', 'uq_s65_bank_import_hash');
            });
        }

        if (! Schema::hasTable('bank_statement_lines')) {
            Schema::create('bank_statement_lines', function (Blueprint $table) {
                $table->id();
                $table->foreignId('bank_statement_import_id')->constrained('bank_statement_imports')->cascadeOnDelete();
                $table->unsignedInteger('line_number');
                $table->char('row_hash', 64);
                $table->date('transaction_date');
                $table->date('value_date')->nullable();
                $table->string('bank_reference', 120)->nullable();
                $table->string('narration', 500)->nullable();
                $table->string('payer_name', 160)->nullable();
                $table->decimal('credit_amount', 12, 2)->default('0.00');
                $table->decimal('debit_amount', 12, 2)->default('0.00');
                $table->string('currency', 10)->default('KES');
                $table->string('extracted_reference', 120)->nullable();
                $table->string('reconciliation_status', 30)->default('unmatched');
                $table->string('mismatch_reason', 255)->nullable();
                $table->foreignId('matched_student_profile_id')->nullable()->constrained('student_profiles')->restrictOnDelete();
                $table->foreignId('matched_invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
                $table->foreignId('matched_payment_id')->nullable()->constrained('payments')->restrictOnDelete();
                $table->foreignId('reconciled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reconciled_at')->nullable();
                $table->text('resolution_notes')->nullable();
                $table->json('raw_row')->nullable();
                $table->timestamps();

                $table->unique('row_hash', 'uq_s65_bank_line_hash');
                $table->index('reconciliation_status', 'idx_s65_bank_line_recon_status');
                $table->index('bank_reference', 'idx_s65_bank_line_ref');
                $table->index('transaction_date', 'idx_s65_bank_line_date');
            });
        }

        $this->syncStage65Permissions();
    }

    public function down(): void
    {
        if (Schema::hasTable('bank_statement_lines')) {
            Schema::dropIfExists('bank_statement_lines');
        }
        if (Schema::hasTable('bank_statement_imports')) {
            Schema::dropIfExists('bank_statement_imports');
        }
        if (Schema::hasTable('mpesa_transactions')) {
            Schema::dropIfExists('mpesa_transactions');
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                foreach (['verified_by', 'reconciled_by'] as $fkCol) {
                    if (Schema::hasColumn('payments', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                $dropCols = array_values(array_filter(
                    ['provider', 'payer_phone', 'payer_name', 'verified_at', 'reconciled_at', 'provider_metadata'],
                    static fn (string $c) => Schema::hasColumn('payments', $c)
                ));
                if (! empty($dropCols)) {
                    $table->dropColumn($dropCols);
                }
            });
        }
    }

    private function syncStage65Permissions(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $now = now();
        $perms = [
            ['name' => 'Reconcile External Transactions', 'slug' => 'finance.reconcile', 'group' => 'finance'],
            ['name' => 'Import Bank Statements', 'slug' => 'finance.import_statements', 'group' => 'finance'],
            ['name' => 'Verify Provider Payments', 'slug' => 'finance.verify_payments', 'group' => 'finance'],
        ];

        $permIds = [];
        foreach ($perms as $p) {
            $existing = DB::table('permissions')->where('slug', $p['slug'])->first();
            if ($existing) {
                $permIds[] = $existing->id;
            } else {
                $permIds[] = DB::table('permissions')->insertGetId([
                    'name' => $p['name'],
                    'slug' => $p['slug'],
                    'group' => $p['group'],
                    'description' => $p['name'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $roleIds = DB::table('roles')
            ->whereIn('slug', ['finance_officer', 'super_admin'])
            ->pluck('id')
            ->all();

        foreach ($roleIds as $roleId) {
            foreach ($permIds as $permId) {
                $exists = DB::table('permission_role')
                    ->where('role_id', $roleId)
                    ->where('permission_id', $permId)
                    ->exists();
                if (! $exists) {
                    DB::table('permission_role')->insert([
                        'role_id' => $roleId,
                        'permission_id' => $permId,
                    ]);
                }
            }
        }
    }
};
