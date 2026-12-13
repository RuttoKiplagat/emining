<?php

declare(strict_types=1);

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('payments')) {
            if (DB::getDriverName() === 'sqlite') {
                Schema::table('payments', function (Blueprint $table) {
                    $table->decimal('amount', 12, 2)->change();
                    $table->string('payment_method', 40)->default('cash')->change();
                    $table->string('status', 30)->default('completed')->change();
                });
            } else {
                DB::statement("ALTER TABLE `payments` MODIFY `amount` DECIMAL(12,2) NOT NULL, MODIFY `payment_method` VARCHAR(40) NOT NULL DEFAULT 'cash', MODIFY `status` VARCHAR(30) NOT NULL DEFAULT 'completed'");
            }

            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasColumn('payments', 'receipt_number')) {
                    $table->string('receipt_number', 50)->nullable()->after('id');
                }
                if (! Schema::hasColumn('payments', 'student_account_id')) {
                    $table->foreignId('student_account_id')->nullable()->after('receipt_number')->constrained('student_accounts')->restrictOnDelete();
                }
                if (! Schema::hasColumn('payments', 'currency')) {
                    $table->string('currency', 10)->default('KES')->after('amount');
                }
                if (! Schema::hasColumn('payments', 'allocated_amount')) {
                    $table->decimal('allocated_amount', 12, 2)->default(0)->after('currency');
                }
                if (! Schema::hasColumn('payments', 'unallocated_amount')) {
                    $table->decimal('unallocated_amount', 12, 2)->default(0)->after('allocated_amount');
                }
                if (! Schema::hasColumn('payments', 'external_reference')) {
                    $table->string('external_reference', 120)->nullable()->after('reference_number');
                }
                if (! Schema::hasColumn('payments', 'idempotency_key')) {
                    $table->string('idempotency_key', 100)->nullable()->after('external_reference');
                }
                if (! Schema::hasColumn('payments', 'verification_status')) {
                    $table->string('verification_status', 40)->default('manual_entry')->after('status');
                }
                if (! Schema::hasColumn('payments', 'description')) {
                    $table->string('description', 255)->nullable()->after('verification_status');
                }
                if (! Schema::hasColumn('payments', 'student_name_snapshot')) {
                    $table->string('student_name_snapshot', 160)->nullable()->after('remarks');
                }
                if (! Schema::hasColumn('payments', 'admission_number_snapshot')) {
                    $table->string('admission_number_snapshot', 60)->nullable()->after('student_name_snapshot');
                }
                if (! Schema::hasColumn('payments', 'recorded_at')) {
                    $table->timestamp('recorded_at')->nullable()->after('payment_date');
                }
                if (! Schema::hasColumn('payments', 'created_by')) {
                    $table->foreignId('created_by')->nullable()->after('processed_by')->constrained('users')->nullOnDelete();
                }
                if (! Schema::hasColumn('payments', 'updated_by')) {
                    $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
                }
            });

            Schema::table('payments', function (Blueprint $table) {
                if (! Schema::hasIndex('payments', 'uq_s63_payments_receipt_number')) {
                    $table->unique('receipt_number', 'uq_s63_payments_receipt_number');
                }
                if (! Schema::hasIndex('payments', 'uq_s63_payments_external_ref')) {
                    $table->unique('external_reference', 'uq_s63_payments_external_ref');
                }
                if (! Schema::hasIndex('payments', 'uq_s63_payments_idempotency_key')) {
                    $table->unique('idempotency_key', 'uq_s63_payments_idempotency_key');
                }
                if (! Schema::hasIndex('payments', 'idx_s63_payments_student_date')) {
                    $table->index(['student_profile_id', 'payment_date', 'status'], 'idx_s63_payments_student_date');
                }
            });
        }

        if (! Schema::hasTable('payment_allocations')) {
            Schema::create('payment_allocations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('payment_id')->constrained('payments')->restrictOnDelete();
                $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
                $table->foreignId('student_profile_id')->constrained('student_profiles')->restrictOnDelete();
                $table->foreignId('student_account_id')->nullable()->constrained('student_accounts')->restrictOnDelete();
                $table->decimal('amount', 12, 2);
                $table->timestamp('allocated_at')->nullable();
                $table->foreignId('allocated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('notes', 255)->nullable();
                $table->timestamps();

                $table->unique(['payment_id', 'invoice_id'], 'uq_s63_payment_invoice_alloc');
                $table->index(['invoice_id', 'allocated_at'], 'idx_s63_alloc_invoice');
                $table->index(['student_profile_id', 'allocated_at'], 'idx_s63_alloc_student');
            });
        }

        // Non-destructive backfill of existing payments and invoice allocations
        $defaultCurrency = DB::table('settings')->where('key', 'currency')->value('value') ?: 'KES';
        $payments = DB::table('payments')->orderBy('id')->get();
        $allocatedPerInvoice = [];

        foreach ($payments as $p) {
            $student = DB::table('student_profiles')->where('id', $p->student_profile_id)->first();
            $account = DB::table('student_accounts')->where('student_profile_id', $p->student_profile_id)->first();

            $yearPart = $p->payment_date ? substr((string) $p->payment_date, 0, 4) : ($p->created_at ? substr((string) $p->created_at, 0, 4) : date('Y'));
            $receiptNo = $p->receipt_number ?: sprintf('RCP-%s-%06d', $yearPart, $p->id);
            $amountStr = Money::fromDecimalString($p->amount ?? '0.00');
            $allocatedStr = '0.00';

            if ($p->status === 'completed' && $p->invoice_id) {
                $inv = DB::table('invoices')->where('id', $p->invoice_id)->first();
                if ($inv && $inv->status !== 'cancelled' && $inv->status !== 'draft') {
                    $invTotal = Money::fromDecimalString($inv->amount ?? '0.00');
                    $alreadyForInv = $allocatedPerInvoice[$inv->id] ?? '0.00';
                    $room = Money::maxZero(Money::sub($invTotal, $alreadyForInv));
                    $alloc = Money::compare($amountStr, $room) > 0 ? $room : $amountStr;

                    if (Money::isPositive($alloc)) {
                        $existsAlloc = DB::table('payment_allocations')
                            ->where('payment_id', $p->id)
                            ->where('invoice_id', $inv->id)
                            ->exists();

                        if (! $existsAlloc) {
                            DB::table('payment_allocations')->insert([
                                'payment_id' => $p->id,
                                'invoice_id' => $inv->id,
                                'student_profile_id' => $p->student_profile_id,
                                'student_account_id' => $account?->id,
                                'amount' => $alloc,
                                'allocated_at' => $p->payment_date ?: ($p->created_at ?: now()),
                                'allocated_by' => $p->processed_by,
                                'notes' => 'Historical payment backfill allocation',
                                'created_at' => $p->created_at ?: now(),
                                'updated_at' => $p->updated_at ?: now(),
                            ]);
                        }
                        $allocatedPerInvoice[$inv->id] = Money::add($alreadyForInv, $alloc);
                        $allocatedStr = $alloc;
                    }
                }
            }

            $unallocatedStr = Money::maxZero(Money::sub($amountStr, $allocatedStr));
            $studentName = $p->student_name_snapshot ?: ($student ? trim($student->first_name.' '.$student->last_name) : null);
            $admissionNo = $p->admission_number_snapshot ?: ($student?->admission_number ?? null);

            DB::table('payments')->where('id', $p->id)->update([
                'receipt_number' => $receiptNo,
                'student_account_id' => $p->student_account_id ?: $account?->id,
                'currency' => $p->currency ?: ($account?->currency ?: $defaultCurrency),
                'allocated_amount' => $allocatedStr,
                'unallocated_amount' => $unallocatedStr,
                'external_reference' => $p->external_reference ?: ($p->reference_number ?: null),
                'verification_status' => $p->verification_status ?: 'manual_entry',
                'student_name_snapshot' => $studentName,
                'admission_number_snapshot' => $admissionNo,
                'recorded_at' => $p->recorded_at ?: ($p->created_at ?: $p->payment_date),
                'created_by' => $p->created_by ?: $p->processed_by,
            ]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payment_allocations')) {
            Schema::dropIfExists('payment_allocations');
        }

        if (Schema::hasTable('payments')) {
            Schema::table('payments', function (Blueprint $table) {
                foreach (['idx_s63_payments_student_date', 'uq_s63_payments_idempotency_key', 'uq_s63_payments_external_ref', 'uq_s63_payments_receipt_number'] as $idx) {
                    if (Schema::hasIndex('payments', $idx)) {
                        $table->dropIndex($idx);
                    }
                }
                foreach (['student_account_id', 'created_by', 'updated_by'] as $fkCol) {
                    if (Schema::hasColumn('payments', $fkCol)) {
                        $table->dropConstrainedForeignId($fkCol);
                    }
                }
                foreach ([
                    'receipt_number',
                    'currency',
                    'allocated_amount',
                    'unallocated_amount',
                    'external_reference',
                    'idempotency_key',
                    'verification_status',
                    'description',
                    'student_name_snapshot',
                    'admission_number_snapshot',
                    'recorded_at',
                ] as $col) {
                    if (Schema::hasColumn('payments', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
